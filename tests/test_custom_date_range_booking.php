<?php
/**
 * Integration Test: Custom Date-Range Ticket Booking (7-Day Event, 3-Day Selection)
 */

require_once __DIR__ . '/../wordpress/wp-load.php';

$passed = 0;
$failed = 0;

function ep_cdr_assert($cond, $name, $detail = '') {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}" . ($detail !== '' ? " - {$detail}" : '') . "\n";
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " - {$detail}" : '') . "\n";
    }
}

wp_set_current_user(1);

$ts   = time();
$day0 = date('Y-m-d', strtotime('+9 days'));
$day1 = date('Y-m-d', strtotime('+10 days'));
$day2 = date('Y-m-d', strtotime('+11 days'));
$day3 = date('Y-m-d', strtotime('+12 days'));
$day4 = date('Y-m-d', strtotime('+13 days'));
$day7 = date('Y-m-d', strtotime('+16 days'));
$day8 = date('Y-m-d', strtotime('+17 days'));

$event_id        = 0;
$created_orders  = [];
$created_tickets = [];

try {
    // 1. Create a 7-day event
    $event_id = wp_insert_post([
        'post_title'  => "7-Day Namibia Trade Expo {$ts}",
        'post_status' => 'publish',
        'post_type'   => 'ep_event',
        'post_author' => 1,
    ]);
    update_post_meta($event_id, '_ep_event_type', 'ticketed');
    update_post_meta($event_id, '_ep_event_date', $day1);
    update_post_meta($event_id, '_ep_event_end_date', $day7);
    update_post_meta($event_id, '_ep_ticket_tiers', [
        'daily' => [
            'id'                 => 'daily',
            'name'               => 'Daily Pass',
            'price'              => 150.00,
            'total_quantity'     => 100,
            'available_quantity' => 100,
            'sold_quantity'      => 0,
            'pass_type'          => TicketPassType::SINGLE_DAY,
        ],
    ]);
    update_post_meta($event_id, '_ep_min_price', 150.00);

    $range = eventpass_get_event_date_range($event_id);
    ep_cdr_assert(
        $range['is_multi_day'] === true && count($range['days']) === 7,
        'CDR01 - 7-day event date range computed accurately'
    );

    // 2. Reject end < start and out-of-range dates
    $err_rev = eventpass_create_order([
        'event_id'           => $event_id,
        'items'              => ['daily' => 1],
        'ticket_start_dates' => ['daily' => $day3],
        'ticket_end_dates'   => ['daily' => $day1],
        'customer_name'      => 'Bad Range',
        'customer_email'     => "bad1_{$ts}@example.com",
        'user_id'            => 1,
        'payment_method'     => PaymentMethod::EFT,
    ]);
    $err_out = eventpass_create_order([
        'event_id'           => $event_id,
        'items'              => ['daily' => 1],
        'ticket_start_dates' => ['daily' => $day1],
        'ticket_end_dates'   => ['daily' => $day8],
        'customer_name'      => 'Out Range',
        'customer_email'     => "bad2_{$ts}@example.com",
        'user_id'            => 1,
        'payment_method'     => PaymentMethod::EFT,
    ]);
    ep_cdr_assert(
        is_wp_error($err_rev) && is_wp_error($err_out),
        'CDR02 - Rejects end date before start date and dates outside 7-day event range'
    );

    // 3. Book a 3-day ticket (day1 - day3) at N$ 150/day => N$ 450.00 total, 1 QR ticket
    $order_id = eventpass_create_order([
        'event_id'           => $event_id,
        'items'              => ['daily' => 1],
        'ticket_start_dates' => ['daily' => $day1],
        'ticket_end_dates'   => ['daily' => $day3],
        'customer_name'      => 'Three Day Visitor',
        'customer_email'     => "cdr_{$ts}@example.com",
        'user_id'            => 1,
        'payment_method'     => PaymentMethod::EFT,
    ]);
    $created_orders[] = $order_id;
    $comp = eventpass_complete_order($order_id, PaymentMethod::EFT);
    $tid  = $comp['tickets'][0]['ticket_id'] ?? 0;
    $tok  = $comp['tickets'][0]['token'] ?? '';
    $created_tickets[] = $tid;

    ep_cdr_assert(
        !is_wp_error($order_id) &&
        floatval($comp['total']) === 450.00 &&
        count($comp['tickets']) === 1 &&
        get_post_meta($tid, '_ep_ticket_valid_date', true) === $day1 &&
        get_post_meta($tid, '_ep_ticket_valid_end_date', true) === $day3 &&
        intval(get_post_meta($tid, '_ep_ticket_valid_days', true)) === 3,
        'CDR03 - 3-day selection priced at N$ 450.00 (3 x 150) and issues 1 QR ticket storing start & end dates'
    );

    // 4. Scan before start (day0), on days 1..3 (1 entry/day, duplicate blocked), and after end (day4)
    $s_before = eventpass_validate_ticket_scan($tok, $event_id, $day0);
    $s_d1_ok  = eventpass_validate_ticket_scan($tok, $event_id, $day1);
    $s_d1_dup = eventpass_validate_ticket_scan($tok, $event_id, $day1);
    $s_d2_ok  = eventpass_validate_ticket_scan($tok, $event_id, $day2);
    $s_d2_dup = eventpass_validate_ticket_scan($tok, $event_id, $day2);
    $s_d3_ok  = eventpass_validate_ticket_scan($tok, $event_id, $day3);
    $s_after  = eventpass_validate_ticket_scan($tok, $event_id, $day4);

    ep_cdr_assert(
        $s_before['result'] === TicketStatus::WRONG_DATE &&
        $s_d1_ok['result'] === TicketStatus::VALID &&
        $s_d1_dup['result'] === TicketStatus::ALREADY_USED &&
        $s_d2_ok['result'] === TicketStatus::VALID &&
        $s_d2_dup['result'] === TicketStatus::ALREADY_USED &&
        $s_d3_ok['result'] === TicketStatus::VALID &&
        $s_after['result'] === TicketStatus::WRONG_DATE,
        'CDR04 - QR allows 1 entry/day across Days 1-3, blocks same-day duplicates, and rejects Day 0 & Day 4'
    );

    // 5. Gate attendance stats reflect the checked-in pass
    $stats = eventpass_get_gate_attendance_stats($event_id);
    ep_cdr_assert(
        $stats['total_sold'] === 1 && $stats['checked_in'] === 1 && $stats['remaining'] === 0,
        'CDR05 - Gate attendance stats reflect checked-in custom date-range ticket'
    );
} finally {
    foreach ($created_tickets as $tid) {
        if ($tid) wp_delete_post($tid, true);
    }
    foreach ($created_orders as $oid) {
        if ($oid && !is_wp_error($oid)) wp_delete_post($oid, true);
    }
    if ($event_id && !is_wp_error($event_id)) wp_delete_post($event_id, true);
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
