<?php
/**
 * Integration Test: Admin Email Notification on Customer EFT Reference Submission
 */

require_once __DIR__ . '/../wordpress/wp-load.php';

$passed = 0;
$failed = 0;

function ep_eft_assert($cond, $name, $detail = '') {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}" . ($detail !== '' ? " - {$detail}" : '') . "\n";
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " - {$detail}" : '') . "\n";
    }
}

$orig_notifs = get_option('ep_admin_notifications', []);
$captured_mails = [];
$simulate_mail_fail = false;

add_filter('pre_wp_mail', function ($null, $atts) use (&$captured_mails, &$simulate_mail_fail) {
    $captured_mails[] = $atts;
    return $simulate_mail_fail ? false : true;
}, 99, 2);

$ts = time();
$cust_id = wp_insert_user([
    'user_login'   => "ep_eft_cust_{$ts}",
    'user_email'   => "ep_eft_cust_{$ts}@example.com",
    'user_pass'    => 'TestCust@2026',
    'display_name' => 'Selma Shikongo',
    'role'         => 'event_customer',
]);

$event_id = wp_insert_post([
    'post_title'  => "Windhoek Jazz Test {$ts}",
    'post_status' => 'publish',
    'post_type'   => 'ep_event',
    'post_author' => 1,
]);

$order_id = 0;

try {
    update_post_meta($event_id, '_ep_event_type', 'ticketed');
    update_post_meta($event_id, '_ep_event_date', date('Y-m-d', strtotime('+14 days')));
    update_post_meta($event_id, '_ep_ticket_tiers', [
        'general' => [
            'id'                 => 'general',
            'name'               => 'General Admission',
            'price'              => 250.00,
            'total_quantity'     => 50,
            'available_quantity' => 50,
            'sold_quantity'      => 0,
        ],
    ]);
    update_post_meta($event_id, '_ep_min_price', 250.00);

    $order_id = eventpass_create_order([
        'event_id'       => $event_id,
        'items'          => ['general' => 2],
        'customer_name'  => 'Selma Shikongo',
        'customer_email' => "ep_eft_cust_{$ts}@example.com",
        'customer_phone' => '+264 81 555 1234',
        'user_id'        => $cust_id,
        'payment_method' => PaymentMethod::EFT,
    ]);

    ep_eft_assert(!is_wp_error($order_id) && $order_id > 0, 'EFT01 - Pending EFT order created');

    update_post_meta($order_id, '_ep_eft_status', EftStatus::AWAITING_PAYMENT);
    $booking_ref = get_post_meta($order_id, '_ep_order_number', true);

    // Simulate customer submitting EFT reference
    $ref_chk = eventpass_validate_eft_reference('fnb99887766', $order_id);
    ep_eft_assert(!empty($ref_chk['valid']) && $ref_chk['normalized'] === 'FNB99887766', 'EFT02 - Customer EFT reference validated and uppercased');

    update_post_meta($order_id, '_ep_eft_customer_ref', $ref_chk['normalized']);
    update_post_meta($order_id, '_ep_eft_customer_note', 'Paid via FNB App');
    update_post_meta($order_id, '_ep_eft_submitted_at', current_time('mysql'));
    update_post_meta($order_id, '_ep_eft_status', EftStatus::PROOF_SUBMITTED);

    $captured_mails = [];
    $sent = EventPass_Notification_Engine::notify_admin_eft_proof_submitted($order_id);
    $mail_body = $captured_mails[0]['message'] ?? '';

    ep_eft_assert(
        $sent === true &&
        count($captured_mails) === 1 &&
        $captured_mails[0]['to'] === 'admin@eventpass.com.na' &&
        strpos($mail_body, 'Selma Shikongo') !== false &&
        strpos($mail_body, $booking_ref) !== false &&
        strpos($mail_body, "Windhoek Jazz Test {$ts}") !== false &&
        strpos($mail_body, 'FNB99887766') !== false &&
        strpos($mail_body, 'N$ 500.00') !== false,
        'EFT03 - Admin email sent to admin@eventpass.com.na with customer, booking ref, event, payment ref, and amount'
    );

    // Order must remain pending with 0 QR tickets until Admin manually verifies
    $tickets_before_verify = get_posts([
        'post_type'   => 'ep_ticket',
        'post_status' => 'any',
        'meta_key'    => '_ep_ticket_order_id',
        'meta_value'  => $order_id,
        'fields'      => 'ids',
    ]);
    ep_eft_assert(
        get_post_meta($order_id, '_ep_order_payment_status', true) === OrderStatus::PENDING &&
        count($tickets_before_verify) === 0,
        'EFT04 - Order remains pending with 0 QR tickets before manual Admin verification'
    );

    // Email failure must not throw or interrupt EFT workflow (use distinct ref to bypass same-request anti-dup cache)
    update_post_meta($order_id, '_ep_eft_customer_ref', 'FNB99887799');
    $simulate_mail_fail = true;
    $failed_res = EventPass_Notification_Engine::notify_admin_eft_proof_submitted($order_id);
    ep_eft_assert(
        $failed_res === false &&
        get_post_meta($order_id, '_ep_eft_customer_ref', true) === 'FNB99887799',
        'EFT05 - Email failure returns false gracefully without interrupting EFT submission'
    );
    $simulate_mail_fail = false;

    // Manual Admin verification issues QR tickets
    $completed = eventpass_complete_order($order_id, PaymentMethod::EFT);
    $tickets_after_verify = get_posts([
        'post_type'   => 'ep_ticket',
        'post_status' => 'any',
        'meta_key'    => '_ep_ticket_order_id',
        'meta_value'  => $order_id,
        'fields'      => 'ids',
    ]);
    ep_eft_assert(
        is_array($completed) && !is_wp_error($completed) &&
        get_post_meta($order_id, '_ep_order_payment_status', true) === OrderStatus::COMPLETED &&
        count($tickets_after_verify) === 2,
        'EFT06 - Manual Admin verification completes order and issues 2 QR tickets'
    );
} finally {
    if ($order_id > 0) {
        $tkts = get_posts([
            'post_type'   => 'ep_ticket',
            'post_status' => 'any',
            'meta_key'    => '_ep_ticket_order_id',
            'meta_value'  => $order_id,
            'fields'      => 'ids',
        ]);
        foreach ($tkts as $tid) {
            wp_delete_post($tid, true);
        }
        wp_delete_post($order_id, true);
    }
    if ($event_id && !is_wp_error($event_id)) {
        wp_delete_post($event_id, true);
    }
    if ($cust_id && !is_wp_error($cust_id)) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user($cust_id);
    }
    update_option('ep_admin_notifications', $orig_notifs, false);
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
