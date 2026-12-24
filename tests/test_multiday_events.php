<?php
/**
 * Integration Test Suite: Multi-Day Events, Single-Day & All-Days Tickets, and QR Scanning
 */

require_once __DIR__ . '/../wordpress/wp-load.php';

$passed = 0;
$failed = 0;

function ep_md_assert($cond, $name, $detail = '') {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}" . ($detail !== '' ? " - {$detail}" : '') . "\n";
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " - {$detail}" : '') . "\n";
    }
}

wp_set_current_user(1); // Admin context for scanner validation

$ts   = time();
$day0 = date('Y-m-d', strtotime('+9 days'));
$day1 = date('Y-m-d', strtotime('+10 days'));
$day2 = date('Y-m-d', strtotime('+11 days'));
$day3 = date('Y-m-d', strtotime('+12 days'));

$multi_event_id  = 0;
$legacy_event_id = 0;
$created_orders  = [];
$created_tickets = [];

try {
    // 1. Date range validation
    $bad_range = eventpass_validate_event_date_range($day2, $day1, false);
    $ok_range  = eventpass_validate_event_date_range($day1, $day3, false);
    ep_md_assert(is_wp_error($bad_range) && $ok_range === true, 'MD01 - Event date range validation rejects end < start and accepts valid range');

    // 2. Create 3-day event with Single-Day & All-Days tiers
    $multi_event_id = wp_insert_post([
        'post_title'  => "Namibia Expo {$ts}",
        'post_status' => 'publish',
        'post_type'   => 'ep_event',
        'post_author' => 1,
    ]);
    update_post_meta($multi_event_id, '_ep_event_type', 'ticketed');
    update_post_meta($multi_event_id, '_ep_event_date', $day1);
    update_post_meta($multi_event_id, '_ep_event_end_date', $day3);
    update_post_meta($multi_event_id, '_ep_ticket_tiers', [
        'day_pass' => [
            'id'                 => 'day_pass',
            'name'               => 'Day Pass',
            'price'              => 150.00,
            'total_quantity'     => 50,
            'available_quantity' => 50,
            'sold_quantity'      => 0,
            'pass_type'          => TicketPassType::SINGLE_DAY,
        ],
        'full_pass' => [
            'id'                 => 'full_pass',
            'name'               => 'Full 3-Day Expo Pass',
            'price'              => 380.00,
            'total_quantity'     => 30,
            'available_quantity' => 30,
            'sold_quantity'      => 0,
            'pass_type'          => TicketPassType::ALL_DAYS,
        ],
    ]);
    update_post_meta($multi_event_id, '_ep_min_price', 150.00);

    $range = eventpass_get_event_date_range($multi_event_id);
    ep_md_assert(
        $range['is_multi_day'] === true && $range['days'] === [$day1, $day2, $day3],
        'MD02 - Multi-day range helper computes 3 days accurately'
    );

    // 3. Reject Single-Day checkout with out-of-range date
    $bad_order = eventpass_create_order([
        'event_id'       => $multi_event_id,
        'items'          => ['day_pass' => 1],
        'ticket_dates'   => ['day_pass' => $day0],
        'customer_name'  => 'Test Buyer',
        'customer_email' => "buyer_{$ts}@example.com",
        'user_id'        => 1,
        'payment_method' => PaymentMethod::EFT,
    ]);
    ep_md_assert(is_wp_error($bad_order), 'MD03 - Single-Day checkout rejects date outside event range');

    // 4. Create & complete Single-Day order (day2) + All-Days order
    $ord_single = eventpass_create_order([
        'event_id'       => $multi_event_id,
        'items'          => ['day_pass' => 1],
        'ticket_dates'   => ['day_pass' => $day2],
        'customer_name'  => 'Single Day Guest',
        'customer_email' => "single_{$ts}@example.com",
        'user_id'        => 1,
        'payment_method' => PaymentMethod::EFT,
    ]);
    $created_orders[] = $ord_single;
    $comp_single = eventpass_complete_order($ord_single, PaymentMethod::EFT);
    $single_tid  = $comp_single['tickets'][0]['ticket_id'] ?? 0;
    $single_tok  = $comp_single['tickets'][0]['token'] ?? '';
    $created_tickets[] = $single_tid;

    $ord_all = eventpass_create_order([
        'event_id'       => $multi_event_id,
        'items'          => ['full_pass' => 1],
        'customer_name'  => 'All Days VIP',
        'customer_email' => "all_{$ts}@example.com",
        'user_id'        => 1,
        'payment_method' => PaymentMethod::EFT,
    ]);
    $created_orders[] = $ord_all;
    $comp_all = eventpass_complete_order($ord_all, PaymentMethod::EFT);
    $all_tid  = $comp_all['tickets'][0]['ticket_id'] ?? 0;
    $all_tok  = $comp_all['tickets'][0]['token'] ?? '';
    $created_tickets[] = $all_tid;

    ep_md_assert(
        get_post_meta($single_tid, '_ep_ticket_pass_type', true) === TicketPassType::SINGLE_DAY &&
        get_post_meta($single_tid, '_ep_ticket_valid_date', true) === $day2 &&
        get_post_meta($all_tid, '_ep_ticket_pass_type', true) === TicketPassType::ALL_DAYS &&
        get_post_meta($all_tid, '_ep_ticket_valid_date', true) === '',
        'MD04 - Tickets persist pass_type and valid_date accurately'
    );

    // 5. QR validation for Single-Day Ticket (day2)
    $scan_s_wrong = eventpass_validate_ticket_scan($single_tok, $multi_event_id, $day1);
    $scan_s_ok    = eventpass_validate_ticket_scan($single_tok, $multi_event_id, $day2);
    $scan_s_dup   = eventpass_validate_ticket_scan($single_tok, $multi_event_id, $day2);
    ep_md_assert(
        $scan_s_wrong['result'] === TicketStatus::WRONG_DATE &&
        $scan_s_ok['result'] === TicketStatus::VALID &&
        $scan_s_dup['result'] === TicketStatus::ALREADY_USED,
        'MD05 - Single-Day QR rejected on wrong day, approved on selected day, rejected on duplicate'
    );

    // 6. QR validation for All-Days Ticket
    $scan_a_out  = eventpass_validate_ticket_scan($all_tok, $multi_event_id, $day0);
    $scan_a_d1   = eventpass_validate_ticket_scan($all_tok, $multi_event_id, $day1);
    $scan_a_d1_2 = eventpass_validate_ticket_scan($all_tok, $multi_event_id, $day1);
    $scan_a_d2   = eventpass_validate_ticket_scan($all_tok, $multi_event_id, $day2);
    $scan_a_d3   = eventpass_validate_ticket_scan($all_tok, $multi_event_id, $day3);
    ep_md_assert(
        $scan_a_out['result'] === TicketStatus::WRONG_DATE &&
        $scan_a_d1['result'] === TicketStatus::VALID &&
        $scan_a_d1_2['result'] === TicketStatus::ALREADY_USED &&
        $scan_a_d2['result'] === TicketStatus::VALID &&
        $scan_a_d3['result'] === TicketStatus::VALID,
        'MD06 - All-Days QR blocks out-of-range & same-day duplicate while allowing entry on Day 1, Day 2, and Day 3'
    );

    // 7. Gate attendance stats & legacy single-day backward compatibility
    $stats = eventpass_get_gate_attendance_stats($multi_event_id);
    ep_md_assert(
        $stats['total_sold'] === 2 && $stats['checked_in'] === 2 && $stats['remaining'] === 0,
        'MD07 - Gate attendance stats count both Single-Day and All-Days checked-in passes accurately'
    );

    $legacy_event_id = wp_insert_post([
        'post_title'  => "Legacy Single Day {$ts}",
        'post_status' => 'publish',
        'post_type'   => 'ep_event',
        'post_author' => 1,
    ]);
    update_post_meta($legacy_event_id, '_ep_event_type', 'ticketed');
    update_post_meta($legacy_event_id, '_ep_event_date', $day1);
    update_post_meta($legacy_event_id, '_ep_ticket_tiers', [
        'general' => [
            'id'                 => 'general',
            'name'               => 'General',
            'price'              => 100.00,
            'total_quantity'     => 20,
            'available_quantity' => 20,
            'sold_quantity'      => 0,
        ],
    ]);
    $ord_leg = eventpass_create_order([
        'event_id'       => $legacy_event_id,
        'items'          => ['general' => 1],
        'customer_name'  => 'Legacy Guest',
        'customer_email' => "leg_{$ts}@example.com",
        'user_id'        => 1,
        'payment_method' => PaymentMethod::EFT,
    ]);
    $created_orders[] = $ord_leg;
    $comp_leg = eventpass_complete_order($ord_leg, PaymentMethod::EFT);
    $leg_tid  = $comp_leg['tickets'][0]['ticket_id'] ?? 0;
    $leg_tok  = $comp_leg['tickets'][0]['token'] ?? '';
    $created_tickets[] = $leg_tid;

    $leg_s1 = eventpass_validate_ticket_scan($leg_tok, $legacy_event_id);
    $leg_s2 = eventpass_validate_ticket_scan($leg_tok, $legacy_event_id);
    ep_md_assert(
        $leg_s1['result'] === TicketStatus::VALID && $leg_s2['result'] === TicketStatus::ALREADY_USED,
        'MD08 - Legacy single-day event checkout and QR scan remain 100% compatible'
    );
} finally {
    foreach ($created_tickets as $tid) {
        if ($tid) wp_delete_post($tid, true);
    }
    foreach ($created_orders as $oid) {
        if ($oid && !is_wp_error($oid)) wp_delete_post($oid, true);
    }
    if ($multi_event_id && !is_wp_error($multi_event_id)) wp_delete_post($multi_event_id, true);
    if ($legacy_event_id && !is_wp_error($legacy_event_id)) wp_delete_post($legacy_event_id, true);
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
