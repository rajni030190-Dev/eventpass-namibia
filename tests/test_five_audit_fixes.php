<?php
/**
 * Automated Verification Suite for 5 Audit Issues:
 * 1. Namibian (+264) Phone Validation
 * 2. Add Event Role-Based Visibility & Permissions
 * 3. Upcoming Event Sales Dates & N$0 Booking Guards
 * 4. EFT Payment Reference Validation (Uppercase, A-Z0-9, Duplicate Prevention)
 * 5. Email Delivery & Notification Triggers
 */
require_once __DIR__ . '/../wordpress/wp-load.php';

$cleanup_posts = [];
$cleanup_users = [];

function a_assert(bool $cond, string $id, string $label, string $detail = '') {
    $st = $cond ? 'PASS' : 'FAIL';
    echo sprintf("[%s] %s - %s%s\n", $st, $id, $label, $detail ? ": $detail" : '');
    if (!$cond) {
        throw new RuntimeException("Assertion failed at $id ($label): $detail");
    }
}

try {
    $ts = time() . '_' . wp_rand(100, 999);

    // 1. Phone Number Validation (+264 only, no +91, no duplicate +264)
    $p1 = eventpass_normalize_namibia_phone('+91 9876543210');
    a_assert(!$p1['valid'], 'PH01', 'Rejects non-Namibian country code (+91)', $p1['error']);

    $p2 = eventpass_normalize_namibia_phone('+264 +264 81 123 4567');
    a_assert(!$p2['valid'], 'PH02', 'Rejects duplicate +264 country code', $p2['error']);

    $p3 = eventpass_normalize_namibia_phone('264264811234567');
    a_assert(!$p3['valid'], 'PH03', 'Rejects duplicate 264264 prefix', $p3['error']);

    $p4 = eventpass_normalize_namibia_phone('0811234567');
    a_assert($p4['valid'] && $p4['normalized'] === '+264 81 123 4567', 'PH04', 'Normalizes local 081... to +264 81 123 4567', $p4['normalized']);

    $p5 = eventpass_normalize_namibia_phone('+264 81 987 6543');
    a_assert($p5['valid'] && $p5['normalized'] === '+264 81 987 6543', 'PH05', 'Preserves existing valid +264 number without corruption', $p5['normalized']);

    // 2. Add Event Role-Based Visibility & Permissions
    $admin_user = get_user_by('login', 'admin');
    $admin_id   = $admin_user ? intval($admin_user->ID) : 1;

    $org_id = wp_insert_user(['user_login' => "audit_org_$ts", 'user_email' => "audit_org_$ts@test.local", 'user_pass' => wp_generate_password(12), 'role' => 'event_organiser']);
    update_user_meta($org_id, '_ep_organiser_status', 'approved');

    $pend_org_id = wp_insert_user(['user_login' => "audit_porg_$ts", 'user_email' => "audit_porg_$ts@test.local", 'user_pass' => wp_generate_password(12), 'role' => 'event_organiser']);
    update_user_meta($pend_org_id, '_ep_organiser_status', 'pending');

    $cust_id = wp_insert_user(['user_login' => "audit_cust_$ts", 'user_email' => "audit_cust_$ts@test.local", 'user_pass' => wp_generate_password(12), 'role' => 'event_customer']);
    $cleanup_users = [$org_id, $pend_org_id, $cust_id];

    a_assert(eventpass_user_can_create_events(get_userdata($admin_id)), 'RB01', 'Admin allowed to create events');
    a_assert(eventpass_user_can_create_events(get_userdata($org_id)), 'RB02', 'Approved organiser allowed to create events');
    a_assert(!eventpass_user_can_create_events(get_userdata($pend_org_id)), 'RB03', 'Pending organiser blocked from creating events');
    a_assert(!eventpass_user_can_create_events(get_userdata($cust_id)), 'RB04', 'Customer blocked from creating events');

    $theme_dir = dirname(__DIR__) . '/wordpress/wp-content/themes/eventpass-theme';
    $hdr = file_get_contents("$theme_dir/header.php");
    $ftr = file_get_contents("$theme_dir/footer.php");
    a_assert(strpos($hdr, 'eventpass_user_can_create_events()') !== false && strpos($ftr, 'eventpass_user_can_create_events()') !== false,
        'RB05', 'Header & Footer gate Add Event visibility with eventpass_user_can_create_events()');

    // 3. Upcoming Events Sales Start/Close & N$0 Booking Guards
    $ev_future_sales = wp_insert_post(['post_title' => "Future Sales $ts", 'post_type' => 'ep_event', 'post_status' => 'publish', 'post_author' => $org_id]);
    $cleanup_posts[] = $ev_future_sales;
    update_post_meta($ev_future_sales, '_ep_event_type', 'ticketed');
    update_post_meta($ev_future_sales, '_ep_event_date', date('Y-m-d', strtotime('+30 days')));
    update_post_meta($ev_future_sales, '_ep_sales_start_date', date('Y-m-d H:i:s', strtotime('+5 days')));
    update_post_meta($ev_future_sales, '_ep_ticket_tiers', [['id' => 't1', 'name' => 'GA', 'price' => 100, 'total_quantity' => 50, 'available_quantity' => 50]]);

    $av_future = eventpass_get_event_booking_availability($ev_future_sales);
    a_assert(!$av_future['allowed'] && $av_future['code'] === 'sales_not_started', 'BK01', 'Blocks booking before ticket sales start date', $av_future['message']);

    $ord_future = eventpass_create_order([
        'event_id' => $ev_future_sales, 'items' => ['t1' => 1], 'customer_name' => 'Test', 'customer_email' => 'test@test.local', 'payment_method' => 'eft',
    ]);
    a_assert(is_wp_error($ord_future) && $ord_future->get_error_code() === 'sales_not_started', 'BK02', 'Backend create_order rejects checkout before sales start date');

    // Unintended N$0 ticket booking
    $ev_zero = wp_insert_post(['post_title' => "Zero Price Event $ts", 'post_type' => 'ep_event', 'post_status' => 'publish', 'post_author' => $org_id]);
    $cleanup_posts[] = $ev_zero;
    update_post_meta($ev_zero, '_ep_event_type', 'ticketed');
    update_post_meta($ev_zero, '_ep_event_date', date('Y-m-d', strtotime('+15 days')));
    update_post_meta($ev_zero, '_ep_ticket_tiers', [['id' => 'tz', 'name' => 'GA', 'price' => 0, 'total_quantity' => 50, 'available_quantity' => 50]]);

    $av_zero = eventpass_get_event_booking_availability($ev_zero);
    a_assert(!$av_zero['allowed'] && $av_zero['code'] === 'invalid_pricing', 'BK03', 'Blocks unintended N$0 ticketed event booking', $av_zero['message']);

    // Non-ticketed free public event remains non_ticketed
    $ev_nt = wp_insert_post(['post_title' => "Free Public $ts", 'post_type' => 'ep_event', 'post_status' => 'publish', 'post_author' => $admin_id]);
    $cleanup_posts[] = $ev_nt;
    update_post_meta($ev_nt, '_ep_event_type', 'non_ticketed');
    $av_nt = eventpass_get_event_booking_availability($ev_nt);
    a_assert(!$av_nt['allowed'] && $av_nt['code'] === 'non_ticketed', 'BK04', 'Non-ticketed free public event stays blocked from checkout');

    // Valid priced upcoming event works
    $ev_ok = wp_insert_post(['post_title' => "Open Sale Event $ts", 'post_type' => 'ep_event', 'post_status' => 'publish', 'post_author' => $org_id]);
    $cleanup_posts[] = $ev_ok;
    update_post_meta($ev_ok, '_ep_event_type', 'ticketed');
    update_post_meta($ev_ok, '_ep_event_date', date('Y-m-d', strtotime('+15 days')));
    update_post_meta($ev_ok, '_ep_ticket_tiers', [['id' => 'tok', 'name' => 'VIP', 'price' => 250, 'total_quantity' => 20, 'available_quantity' => 20]]);

    $ord_ok = eventpass_create_order([
        'event_id' => $ev_ok, 'items' => ['tok' => 1], 'customer_name' => 'Audit Buyer', 'customer_email' => "audit_cust_$ts@test.local", 'customer_phone' => '+264 81 123 4567', 'user_id' => $cust_id, 'payment_method' => 'eft',
    ]);
    a_assert(!is_wp_error($ord_ok) && intval($ord_ok) > 0, 'BK05', 'Valid open upcoming event creates pending EFT order');
    $cleanup_posts[] = intval($ord_ok);

    // 4. EFT Payment Reference Validation
    $r1 = eventpass_validate_eft_reference('ned-12345!');
    a_assert(!$r1['valid'], 'EF01', 'Rejects spaces/special chars in EFT reference', $r1['error']);

    $r2 = eventpass_validate_eft_reference('ned998877', intval($ord_ok));
    a_assert($r2['valid'] && $r2['normalized'] === 'NED998877', 'EF02', 'Auto-uppercases valid alphanumeric EFT reference', $r2['normalized']);
    update_post_meta(intval($ord_ok), '_ep_eft_customer_ref', $r2['normalized']);

    $r3 = eventpass_validate_eft_reference('ned998877', 99999999);
    a_assert(!$r3['valid'], 'EF03', 'Prevents duplicate EFT reference across different orders', $r3['error']);

    // 5. Email Delivery & Notification Triggers
    $diag = EventPass_Brevo_Mailer::validate_config();
    a_assert(is_array($diag) && isset($diag['host'], $diag['port']), 'EM01', 'Brevo SMTP config diagnostic retrieved safely', "host={$diag['host']}:{$diag['port']} configured=" . ($diag['configured'] ? 'yes' : 'no'));

    $e_inst = EventPass_Notification_Engine::notify_eft_booking_instructions(intval($ord_ok));
    a_assert($e_inst === true, 'EM02', 'EFT bank details & instructions email triggered');

    $comp = eventpass_complete_order(intval($ord_ok), PaymentMethod::EFT);
    a_assert(!is_wp_error($comp) && count($comp['tickets'] ?? []) === 1, 'EM03', 'Payment confirmation triggers QR ticket issuance & email');
    foreach ($comp['tickets'] ?? [] as $tk) {
        $cleanup_posts[] = intval($tk['ticket_id']);
    }

    $e_rej = EventPass_Notification_Engine::notify_eft_payment_rejected(intval($ord_ok), 'Test rejection check');
    a_assert($e_rej === true, 'EM04', 'EFT payment rejection notification email triggered');

    $logs = EventPass_Notification_Engine::get_recent_logs(10);
    a_assert(!empty($logs), 'EM05', 'Notification audit log recorded dispatched/intercepted emails', 'RecentCount=' . count($logs) . ', LatestStatus=' . ($logs[0]['status'] ?? 'unknown'));
} finally {
    foreach ($cleanup_posts as $pid) {
        wp_delete_post($pid, true);
    }
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ($cleanup_users as $uid) {
        wp_delete_user($uid);
    }
    echo "[CLEANUP] Removed test posts and users.\n";
}
