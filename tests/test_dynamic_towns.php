<?php
/**
 * Automated Verification Suite for Dynamic Town Management (ep_event_town)
 * Isolates all test terms/events/users and cleans them up on exit.
 */
require_once __DIR__ . '/../wordpress/wp-load.php';

$cleanup_posts = [];
$cleanup_terms = [];
$cleanup_users = [];

function t_assert(bool $cond, string $id, string $label, string $detail = '') {
    $status = $cond ? 'PASS' : 'FAIL';
    echo sprintf("[%s] %s - %s%s\n", $status, $id, $label, $detail ? ": $detail" : '');
    if (!$cond) {
        throw new RuntimeException("Assertion failed at $id ($label): $detail");
    }
}

try {
    $ts = time() . '_' . wp_rand(100, 999);

    // Users
    $admin_user = get_user_by('login', 'admin');
    $admin_id   = $admin_user ? intval($admin_user->ID) : 1;

    $org_id = wp_insert_user([
        'user_login' => "town_org_$ts", 'user_email' => "town_org_$ts@test.local",
        'user_pass' => wp_generate_password(12), 'role' => 'event_organiser',
    ]);
    $cust_id = wp_insert_user([
        'user_login' => "town_cust_$ts", 'user_email' => "town_cust_$ts@test.local",
        'user_pass' => wp_generate_password(12), 'role' => 'event_customer',
    ]);
    $cleanup_users = [$org_id, $cust_id];

    // 1. Default seeded towns & migration
    eventpass_maybe_migrate_towns();
    $approved_map = eventpass_get_namibian_towns();
    t_assert(isset($approved_map['windhoek']) && count($approved_map) >= 17, 'TM01', 'Default Namibian towns seeded & migrated', 'Count=' . count($approved_map));

    // 2. Duplicate town prevention (case-insensitive & whitespace)
    $dup_res = eventpass_create_or_submit_town('  WINDHOEK  ', 'Khomas', $admin_id, true);
    t_assert(is_wp_error($dup_res) && $dup_res->get_error_code() === 'duplicate_town', 'TM02', 'Duplicate town rejected (case-insensitive)');

    // 3. Admin creates a new town -> immediately approved
    $adm_town_name = "TestAdminTown_$ts";
    $adm_res = eventpass_create_or_submit_town($adm_town_name, 'Erongo', $admin_id, true);
    t_assert(!is_wp_error($adm_res) && $adm_res['status'] === TownStatus::APPROVED, 'TM03', 'Admin town creation immediately approved');
    $adm_tid = intval($adm_res['term_id']);
    $cleanup_terms[] = $adm_tid;

    $approved_after_adm = eventpass_get_namibian_towns();
    t_assert(isset($approved_after_adm[$adm_res['slug']]), 'TM04', 'Admin-created town appears in dynamic dropdown');

    // 4. Admin edits town name & region
    $upd_res = eventpass_update_town($adm_tid, "TestAdminTownEdited_$ts", 'Khomas');
    t_assert($upd_res === true, 'TM05', 'Admin town edit succeeds');

    // 5. Organiser submits a new town -> forced Pending Approval (cannot self-approve)
    $org_town_name = "TestOrgTown_$ts";
    $org_res = eventpass_create_or_submit_town($org_town_name, 'Oshana', $org_id, true); // even if flag=true, non-admin user_id forces PENDING
    t_assert(!is_wp_error($org_res) && $org_res['status'] === TownStatus::PENDING, 'TM06', 'Organiser town submission forced to Pending Approval');
    $org_tid = intval($org_res['term_id']);
    $cleanup_terms[] = $org_tid;

    $approved_before_app = eventpass_get_namibian_towns();
    t_assert(!isset($approved_before_app[$org_res['slug']]), 'TM07', 'Pending organiser town hidden from public/organiser dropdowns before approval');

    // 6. REST permission restrictions
    wp_set_current_user(0);
    $req_anon = new WP_REST_Request('POST', '/eventpass/v1/towns/submit');
    $req_anon->set_param('name', "AnonTown_$ts");
    $res_anon = rest_do_request($req_anon);
    t_assert($res_anon->get_status() === 401, 'TM08', 'Logged-out visitor blocked from REST town submission (401)');

    wp_set_current_user($cust_id);
    $req_cust = new WP_REST_Request('POST', '/eventpass/v1/towns/submit');
    $req_cust->set_param('name', "CustTown_$ts");
    $res_cust = rest_do_request($req_cust);
    t_assert($res_cust->get_status() === 403, 'TM09', 'Customer blocked from REST town submission (403)');

    // 7. Admin approves organiser town -> becomes available to all organisers & public filters
    $app_ok = eventpass_update_town_status($org_tid, TownStatus::APPROVED);
    t_assert($app_ok === true, 'TM10', 'Admin approves organiser town');
    $approved_after_app = eventpass_get_namibian_towns();
    t_assert(isset($approved_after_app[$org_res['slug']]), 'TM11', 'Approved town visible in organiser & public dropdowns');

    // 8. Event assignment & public Explore Events filtering
    $ev_id = wp_insert_post([
        'post_title'  => "Town Filter Event $ts",
        'post_type'   => 'ep_event',
        'post_status' => 'publish',
        'post_author' => $org_id,
    ]);
    $cleanup_posts[] = $ev_id;
    update_post_meta($ev_id, '_ep_event_type', 'non_ticketed');
    eventpass_assign_event_town($ev_id, $org_res['slug']);

    $q = new WP_Query([
        'post_type'      => 'ep_event',
        'post_status'    => 'publish',
        'posts_per_page' => 10,
        'fields'         => 'ids',
        'meta_query'     => [['key' => '_ep_event_town', 'value' => $org_res['slug'], 'compare' => 'LIKE']],
    ]);
    t_assert(in_array($ev_id, $q->posts, true), 'TM12', 'Public Explore Events town filter returns event in newly approved town');

    // 9. Safe deletion preserves associated event data
    $del_ok = eventpass_delete_town_safely($org_tid);
    t_assert($del_ok === true, 'TM13', 'Safe town deletion succeeds');
    $cleanup_terms = array_diff($cleanup_terms, [$org_tid]);
    $preserved_slug  = get_post_meta($ev_id, '_ep_event_town', true);
    $preserved_label = get_post_meta($ev_id, '_ep_event_town_label', true);
    t_assert($preserved_slug === $org_res['slug'] && !empty($preserved_label) && get_post_status($ev_id) === 'publish',
        'TM14', 'Deleting town preserves associated event and location label', "slug=$preserved_slug, label=$preserved_label");

    // 10. Simultaneous Admin + Organiser collision notifications (both directions)
    wp_set_current_user($org_id);
    $req_org_dup = new WP_REST_Request('POST', '/eventpass/v1/towns/submit');
    $req_org_dup->set_param('name', "TestAdminTownEdited_$ts");
    $res_org_dup = rest_do_request($req_org_dup);
    $dup_data    = $res_org_dup->get_data();
    t_assert(
        $res_org_dup->get_status() === 409 && ($dup_data['code'] ?? '') === 'duplicate_town' && strpos($dup_data['message'] ?? '', 'Approved') !== false,
        'TM15',
        'Organiser notified with 409 when Admin already added the same town',
        $dup_data['message'] ?? ''
    );

    $pend_name = "TestCollisionPend_$ts";
    $p_org     = eventpass_create_or_submit_town($pend_name, 'Kunene', $org_id, false);
    t_assert(!is_wp_error($p_org) && $p_org['status'] === TownStatus::PENDING, 'TM16a', 'Organiser submits pending town first');
    $cleanup_terms[] = intval($p_org['term_id']);

    $adm_dup = eventpass_create_or_submit_town($pend_name, 'Kunene', $admin_id, true);
    t_assert(
        is_wp_error($adm_dup) && $adm_dup->get_error_code() === 'duplicate_town' && strpos($adm_dup->get_error_message(), 'Pending Approval') !== false,
        'TM16b',
        'Admin notified when Organiser already submitted the same town',
        is_wp_error($adm_dup) ? $adm_dup->get_error_message() : ''
    );
} finally {
    wp_set_current_user(0);
    foreach ($cleanup_posts as $pid) {
        wp_delete_post($pid, true);
    }
    foreach ($cleanup_terms as $tid) {
        wp_delete_term($tid, 'ep_event_town');
    }
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ($cleanup_users as $uid) {
        wp_delete_user($uid);
    }
    echo "[CLEANUP] Removed test posts, terms, and users.\n";
}
