<?php
/**
 * Integration Test: Admin Email & In-System Notification on Organiser Event Submission
 */

require_once __DIR__ . '/../wordpress/wp-load.php';

$passed = 0;
$failed = 0;

function ep_notif_assert($cond, $name, $detail = '') {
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
add_filter('pre_wp_mail', function ($null, $atts) use (&$captured_mails) {
    $captured_mails[] = $atts;
    return true;
}, 10, 2);

$ts = time();
$org_id = wp_insert_user([
    'user_login'   => "ep_test_org_notif_{$ts}",
    'user_email'   => "ep_test_org_notif_{$ts}@example.com",
    'user_pass'    => 'TestOrgPass@2026',
    'display_name' => 'Namibia Test Promoter',
    'role'         => 'event_organiser',
]);

$event_id = wp_insert_post([
    'post_title'  => "Test Pending Gala {$ts}",
    'post_status' => 'pending',
    'post_type'   => 'ep_event',
    'post_author' => $org_id,
]);

try {
    update_post_meta($event_id, '_ep_event_date', '2027-02-14');
    update_post_meta($event_id, '_ep_event_time', '19:30');
    update_post_meta($event_id, '_ep_event_venue', 'Independence Stadium');
    update_post_meta($event_id, '_ep_event_town', 'windhoek');

    $unread_before = EventPass_Notification_Engine::get_unread_admin_notification_count();
    $res1 = EventPass_Notification_Engine::notify_admin_event_submitted($event_id);

    ep_notif_assert(
        $res1 === true &&
        count($captured_mails) === 1 &&
        $captured_mails[0]['to'] === 'admin@eventpass.com.na' &&
        strpos($captured_mails[0]['subject'], 'New Event Pending Approval') !== false &&
        strpos($captured_mails[0]['message'], "Test Pending Gala {$ts}") !== false &&
        strpos($captured_mails[0]['message'], 'Namibia Test Promoter') !== false &&
        strpos($captured_mails[0]['message'], '/admin-dashboard/#ep-pending-events') !== false,
        'AN01 - Sends email exclusively to admin@eventpass.com.na with full event & organiser details'
    );

    $unread_after = EventPass_Notification_Engine::get_unread_admin_notification_count();
    $notifs = EventPass_Notification_Engine::get_admin_notifications();
    $latest = $notifs[0] ?? [];
    ep_notif_assert(
        $unread_after === $unread_before + 1 &&
        !empty($latest['id']) &&
        (int) ($latest['event_id'] ?? 0) === (int) $event_id &&
        empty($latest['read']),
        'AN02 - Adds unread in-system notification for Admin Dashboard'
    );

    $res2 = EventPass_Notification_Engine::notify_admin_event_submitted($event_id);
    ep_notif_assert(
        $res2 === false && count($captured_mails) === 1,
        'AN03 - Prevents duplicate email and duplicate in-system notification'
    );

    $unread_after_one = EventPass_Notification_Engine::mark_admin_notifications_read($latest['id']);
    ep_notif_assert(
        $unread_after_one === $unread_before,
        'AN04 - Marks single notification as read'
    );

    $unread_after_all = EventPass_Notification_Engine::mark_admin_notifications_read('');
    ep_notif_assert(
        $unread_after_all === 0,
        'AN05 - Marks all notifications as read'
    );
} finally {
    if ($event_id && !is_wp_error($event_id)) {
        wp_delete_post($event_id, true);
    }
    if ($org_id && !is_wp_error($org_id)) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user($org_id);
    }
    update_option('ep_admin_notifications', $orig_notifs, false);
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
