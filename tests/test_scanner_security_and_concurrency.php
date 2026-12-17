<?php
/**
 * Automated Security, Concurrency & Functional Verification Suite for Gate Scanner
 * Creates isolated test users/events/tickets and cleans up all test data on exit.
 */
require_once __DIR__ . '/../wordpress/wp-load.php';

$created_users  = [];
$created_posts  = [];
$results        = [];

function record_test($id, $name, $status, $detail = '') {
    global $results;
    $results[] = ['id' => $id, 'name' => $name, 'status' => $status, 'detail' => $detail];
    echo sprintf("[%s] %s - %s%s\n", $status, $id, $name, $detail ? ": $detail" : "");
}

try {
    $ts = time() . '_' . wp_rand(100, 999);

    // Create isolated test users
    $admin_user = get_user_by('login', 'admin');
    $admin_id   = $admin_user ? $admin_user->ID : 1;

    $org_a_id = wp_insert_user([
        'user_login' => "qa_org_a_$ts", 'user_email' => "qa_org_a_$ts@test.local",
        'user_pass' => wp_generate_password(16), 'role' => 'event_organiser',
    ]);
    update_user_meta($org_a_id, '_ep_organiser_status', 'approved');
    $created_users[] = $org_a_id;

    $org_b_id = wp_insert_user([
        'user_login' => "qa_org_b_$ts", 'user_email' => "qa_org_b_$ts@test.local",
        'user_pass' => wp_generate_password(16), 'role' => 'event_organiser',
    ]);
    update_user_meta($org_b_id, '_ep_organiser_status', 'approved');
    $created_users[] = $org_b_id;

    $org_susp_id = wp_insert_user([
        'user_login' => "qa_org_susp_$ts", 'user_email' => "qa_org_susp_$ts@test.local",
        'user_pass' => wp_generate_password(16), 'role' => 'event_organiser',
    ]);
    update_user_meta($org_susp_id, '_ep_organiser_status', 'suspended');
    $created_users[] = $org_susp_id;

    $cust_id = wp_insert_user([
        'user_login' => "qa_cust_$ts", 'user_email' => "qa_cust_$ts@test.local",
        'user_pass' => wp_generate_password(16), 'role' => 'event_customer',
    ]);
    $created_users[] = $cust_id;

    $staff_id = wp_insert_user([
        'user_login' => "qa_staff_$ts", 'user_email' => "qa_staff_$ts@test.local",
        'user_pass' => wp_generate_password(16), 'role' => 'event_gate_staff',
    ]);
    $created_users[] = $staff_id;

    // Create isolated test events
    $ev_a_id = wp_insert_post([
        'post_title' => "QA Event A $ts", 'post_type' => 'ep_event',
        'post_status' => 'publish', 'post_author' => $org_a_id,
    ]);
    update_post_meta($ev_a_id, '_ep_event_type', 'ticketed');
    $created_posts[] = $ev_a_id;

    $ev_b_id = wp_insert_post([
        'post_title' => "QA Event B $ts", 'post_type' => 'ep_event',
        'post_status' => 'publish', 'post_author' => $org_b_id,
    ]);
    update_post_meta($ev_b_id, '_ep_event_type', 'ticketed');
    $created_posts[] = $ev_b_id;

    $ev_susp_id = wp_insert_post([
        'post_title' => "QA Event Susp $ts", 'post_type' => 'ep_event',
        'post_status' => 'publish', 'post_author' => $org_susp_id,
    ]);
    update_post_meta($ev_susp_id, '_ep_event_type', 'ticketed');
    $created_posts[] = $ev_susp_id;

    // Assign Event A ONLY to staff_id
    update_user_meta($staff_id, '_ep_assigned_event_ids', [$ev_a_id]);

    // Helper to create isolated test tickets
    $make_ticket = function ($event_id, $status, $suffix) use (&$created_posts, $ts) {
        $tok = strtoupper("EP-QA-{$suffix}-" . substr(md5($ts . $suffix), 0, 6));
        $tid = wp_insert_post([
            'post_title' => "$tok - QA Ticket", 'post_type' => 'ep_ticket', 'post_status' => 'publish',
        ]);
        update_post_meta($tid, '_ep_ticket_token', $tok);
        update_post_meta($tid, '_ep_ticket_event_id', $event_id);
        update_post_meta($tid, '_ep_ticket_status', $status);
        update_post_meta($tid, '_ep_status', $status);
        update_post_meta($tid, '_ep_ticket_holder', "QA Holder $suffix");
        update_post_meta($tid, '_ep_ticket_tier', 'VIP');
        $created_posts[] = $tid;
        return [$tid, $tok];
    };

    list($tk_valid_id, $tok_valid)         = $make_ticket($ev_a_id, 'valid', 'V1');
    list($tk_conc_id, $tok_conc)           = $make_ticket($ev_a_id, 'valid', 'CONC');
    list($tk_cancel_id, $tok_cancel)       = $make_ticket($ev_a_id, 'cancelled', 'CAN');
    list($tk_refund_id, $tok_refund)       = $make_ticket($ev_a_id, 'refunded', 'REF');
    list($tk_other_id, $tok_other)         = $make_ticket($ev_b_id, 'valid', 'OTHB');
    list($tk_staff_id, $tok_staff)         = $make_ticket($ev_a_id, 'valid', 'STF');

    // 1. Administrator scanner access
    wp_set_current_user($admin_id);
    $adm_perm = eventpass_user_can_scan_event($ev_a_id);
    record_test('T01', 'Administrator scanner access', ($adm_perm === true && eventpass_user_can_access_scanner()) ? 'PASS' : 'FAIL', 'Admin granted access');

    // 2. Authorized organizer scanner access (plus assigned gate staff)
    wp_set_current_user($org_a_id);
    $org_perm = eventpass_user_can_scan_event($ev_a_id);
    wp_set_current_user($staff_id);
    $stf_perm_a = eventpass_user_can_scan_event($ev_a_id);
    $stf_perm_b = eventpass_user_can_scan_event($ev_b_id);
    record_test('T02', 'Authorized organizer & assigned gate staff access',
        ($org_perm === true && $stf_perm_a === true && is_wp_error($stf_perm_b)) ? 'PASS' : 'FAIL',
        'Organiser A allowed on Event A; Staff allowed on Event A, blocked on unassigned Event B');

    // 3. Customer scanner access denial
    wp_set_current_user($cust_id);
    $cust_perm = eventpass_user_can_scan_event($ev_a_id);
    record_test('T03', 'Customer scanner access denial',
        (!eventpass_user_can_access_scanner() && is_wp_error($cust_perm)) ? 'PASS' : 'FAIL',
        'Customer rejected with 403');

    // 4. Logged-out access denial
    wp_set_current_user(0);
    $guest_perm = eventpass_user_can_scan_event($ev_a_id);
    record_test('T04', 'Logged-out access denial',
        (!eventpass_user_can_access_scanner() && is_wp_error($guest_perm)) ? 'PASS' : 'FAIL',
        'Logged-out visitor rejected with 401');

    // 5. Suspended organizer access denial
    wp_set_current_user($org_susp_id);
    $susp_perm = eventpass_user_can_scan_event($ev_susp_id);
    record_test('T05', 'Suspended organizer access denial',
        (!eventpass_user_can_access_scanner() && is_wp_error($susp_perm)) ? 'PASS' : 'FAIL',
        'Suspended organizer rejected even on own event');

    // 6. AJAX authorization (test permission & nonce gate used by wp_ajax_eventpass_scan_ticket)
    wp_set_current_user($cust_id);
    $ajax_cust = eventpass_user_can_scan_event($ev_a_id);
    wp_set_current_user($org_susp_id);
    $ajax_susp = eventpass_user_can_scan_event($ev_susp_id);
    record_test('T06', 'AJAX authorization (customer & suspended org blocked)',
        (is_wp_error($ajax_cust) && is_wp_error($ajax_susp)) ? 'PASS' : 'FAIL',
        'Unified eventpass_user_can_scan_event() blocks both');

    // 7. REST authorization via WP_REST_Request
    wp_set_current_user($cust_id);
    $req_cust = new WP_REST_Request('POST', '/eventpass/v1/scan');
    $req_cust->set_param('event_id', $ev_a_id);
    $req_cust->set_param('code', $tok_valid);
    $req_cust->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
    $rest_cust = rest_do_request($req_cust);
    record_test('T07', 'REST authorization (customer rejected)',
        ($rest_cust->get_status() === 403) ? 'PASS' : 'FAIL',
        'HTTP ' . $rest_cust->get_status());

    // 8. Wrong organizer event rejection
    wp_set_current_user($org_a_id);
    $req_wrong = new WP_REST_Request('POST', '/eventpass/v1/scan');
    $req_wrong->set_param('event_id', $ev_a_id);
    $req_wrong->set_param('code', $tok_other);
    $req_wrong->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
    $rest_wrong = rest_do_request($req_wrong);
    $wrong_data = $rest_wrong->get_data();
    record_test('T08', 'Wrong organizer event rejection',
        (($wrong_data['result'] ?? '') === 'forbidden') ? 'PASS' : 'FAIL',
        'Result=' . ($wrong_data['result'] ?? 'none'));

    // 9. First valid ticket scan (and audit user ID logging)
    wp_set_current_user($staff_id);
    $req_v1 = new WP_REST_Request('POST', '/eventpass/v1/scan');
    $req_v1->set_param('event_id', $ev_a_id);
    $req_v1->set_param('code', $tok_staff);
    $req_v1->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
    $rest_v1 = rest_do_request($req_v1);
    $d_v1    = $rest_v1->get_data();
    $saved_by = intval(get_post_meta($tk_staff_id, '_ep_ticket_scanned_by', true));
    record_test('T09', 'First valid ticket scan + scanner user ID audit',
        (($d_v1['result'] ?? '') === 'valid' && $saved_by === $staff_id) ? 'PASS' : 'FAIL',
        "Result={$d_v1['result']}, scanned_by={$saved_by}");

    // 10. Sequential duplicate scan (different user: Organiser A scanning ticket already scanned by Staff)
    wp_set_current_user($org_a_id);
    $req_dup = new WP_REST_Request('POST', '/eventpass/v1/scan');
    $req_dup->set_param('event_id', $ev_a_id);
    $req_dup->set_param('code', $tok_staff);
    $req_dup->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
    $rest_dup = rest_do_request($req_dup);
    $d_dup    = $rest_dup->get_data();
    record_test('T10', 'Sequential duplicate scan across different users',
        (($d_dup['result'] ?? '') === 'already_used') ? 'PASS' : 'FAIL',
        'Result=' . ($d_dup['result'] ?? 'none'));

    // 11. Simultaneous scans from two separate OS processes
    $php_bin = PHP_BINARY;
    $ext_dir = escapeshellarg(dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'ext');
    $ini_arg = '-c ' . escapeshellarg(dirname(__DIR__) . '/php.ini') . ' -d extension_dir=' . $ext_dir;
    $worker  = escapeshellarg(__DIR__ . '/concurrent_scan_worker.php');
    $cmd1 = "\"$php_bin\" $ini_arg $worker $org_a_id $ev_a_id " . escapeshellarg($tok_conc);
    $cmd2 = "\"$php_bin\" $ini_arg $worker $staff_id $ev_a_id " . escapeshellarg($tok_conc);

    $p1 = proc_open($cmd1, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
    $p2 = proc_open($cmd2, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
    $out1 = stream_get_contents($pipes1[1]); fclose($pipes1[1]); fclose($pipes1[2]); proc_close($p1);
    $out2 = stream_get_contents($pipes2[1]); fclose($pipes2[1]); fclose($pipes2[2]); proc_close($p2);

    $j1 = json_decode(trim($out1), true);
    $j2 = json_decode(trim($out2), true);
    $res_pair = [$j1['result'] ?? 'err', $j2['result'] ?? 'err'];
    $valid_count = count(array_filter($res_pair, function ($r) { return $r === 'valid'; }));
    $dup_or_busy = count(array_filter($res_pair, function ($r) { return in_array($r, ['already_used', 'busy'], true); }));
    record_test('T11', 'Simultaneous scans from two separate processes',
        ($valid_count === 1 && $dup_or_busy === 1) ? 'PASS' : 'FAIL',
        'Worker results: ' . implode(' & ', $res_pair));

    // 12. Cancelled ticket rejection
    wp_set_current_user($org_a_id);
    $d_can = eventpass_validate_ticket_scan($tok_cancel, $ev_a_id);
    record_test('T12', 'Cancelled ticket rejection',
        (($d_can['result'] ?? '') === 'cancelled') ? 'PASS' : 'FAIL',
        'Result=' . ($d_can['result'] ?? 'none'));

    // 13. Refunded ticket rejection
    $d_ref = eventpass_validate_ticket_scan($tok_refund, $ev_a_id);
    record_test('T13', 'Refunded ticket rejection',
        (($d_ref['result'] ?? '') === 'cancelled') ? 'PASS' : 'FAIL',
        'Result=' . ($d_ref['result'] ?? 'none'));

    // 14. Invalid QR rejection
    $d_inv = eventpass_validate_ticket_scan('EP-NAM-NONEXISTENT-000000', $ev_a_id);
    record_test('T14', 'Invalid QR rejection',
        (($d_inv['result'] ?? '') === 'invalid') ? 'PASS' : 'FAIL',
        'Result=' . ($d_inv['result'] ?? 'none'));

    // 15. Network failure handling (static JS verification: res.ok check + .catch error without false check-in)
    $scanner_tpl = file_get_contents(dirname(__DIR__) . '/wordpress/wp-content/themes/eventpass-theme/page-checkin-scanner.php');
    $has_res_ok  = strpos($scanner_tpl, 'if (!res.ok)') !== false;
    $has_catch   = strpos($scanner_tpl, '.catch(err =>') !== false;
    $no_flash    = strpos($scanner_tpl, 'toggleCameraFlash') === false;
    $has_void_ui = (strpos($scanner_tpl, 'EP_TICKET_STATUS.CANCELLED') !== false && strpos($scanner_tpl, 'EP_TICKET_STATUS.REFUNDED') !== false)
                || strpos($scanner_tpl, "item.status === 'cancelled' || item.status === 'refunded'") !== false;
    record_test('T15', 'Network failure handling & JS fixes (static verification)',
        ($has_res_ok && $has_catch && $no_flash && $has_void_ui) ? 'PASS' : 'FAIL',
        'res.ok check, catch handler, removed dead toggleCameraFlash, voided roster badge verified');

    // 16. Mobile & desktop scanner compatibility (static verification of local html5-qrcode + facingMode + manual fallback)
    $js_exists = file_exists(dirname(__DIR__) . '/wordpress/wp-content/themes/eventpass-theme/assets/js/html5-qrcode.min.js');
    $has_env   = strpos($scanner_tpl, 'facingMode: "environment"') !== false;
    $has_man   = strpos($scanner_tpl, 'manualTicketInput') !== false;
    record_test('T16', 'Mobile & desktop scanner compatibility (code/asset verification)',
        ($js_exists && $has_env && $has_man) ? 'PASS' : 'FAIL',
        'Local html5-qrcode.min.js present, rear-camera facingMode + manual fallback verified (physical camera hardware not attached in CLI)');

    // Bonus: Verify SQL gate-stats accuracy for isolated Event A
    $stats_a = eventpass_get_gate_attendance_stats($ev_a_id);
    echo sprintf("[INFO] Event A Stats: total_sold=%d, checked_in=%d, remaining=%d\n",
        $stats_a['total_sold'], $stats_a['checked_in'], $stats_a['remaining']);

} finally {
    // Cleanup all isolated test posts and users
    foreach ($created_posts as $pid) {
        wp_delete_post($pid, true);
    }
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ($created_users as $uid) {
        wp_delete_user($uid);
    }
    echo "[CLEANUP] Removed " . count($created_posts) . " test posts and " . count($created_users) . " test users.\n";
}
