<?php
/**
 * Event Orders & Direct Booking Engine
 *
 * @package EventPass_Namibia
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Register ep_order Custom Post Type
 */
function eventpass_register_order_cpt() {
    $labels = [
        'name'               => __('Orders', 'eventpass-core'),
        'singular_name'      => __('Order', 'eventpass-core'),
        'menu_name'          => __('Bookings & Orders', 'eventpass-core'),
        'name_admin_bar'     => __('Event Order', 'eventpass-core'),
        'add_new'            => __('New Order', 'eventpass-core'),
        'add_new_item'       => __('Add New Order', 'eventpass-core'),
        'new_item'           => __('New Order', 'eventpass-core'),
        'edit_item'          => __('Edit Order', 'eventpass-core'),
        'view_item'          => __('View Order', 'eventpass-core'),
        'all_items'          => __('All Orders', 'eventpass-core'),
        'search_items'       => __('Search Orders', 'eventpass-core'),
    ];

    register_post_type('ep_order', [
        'labels'             => $labels,
        'public'             => false,
        'show_ui'            => true,
        'show_in_menu'       => 'edit.php?post_type=ep_event',
        'supports'           => ['title', 'custom-fields'],
        'show_in_rest'       => false,
    ]);
}
add_action('init', 'eventpass_register_order_cpt');

/**
 * Custom Columns for ep_order in WordPress Admin
 */
function eventpass_ep_order_columns($columns) {
    $new_columns = [
        'cb'              => $columns['cb'],
        'order_number'    => __('Order #', 'eventpass-core'),
        'order_customer'  => __('Customer', 'eventpass-core'),
        'order_event'     => __('Event', 'eventpass-core'),
        'order_total'     => __('Total (NAD)', 'eventpass-core'),
        'order_payment'   => __('Payment Status', 'eventpass-core'),
        'order_tickets'   => __('Tickets Issued', 'eventpass-core'),
        'date'            => __('Date', 'eventpass-core'),
    ];
    return $new_columns;
}
add_filter('manage_ep_order_posts_columns', 'eventpass_ep_order_columns');

/**
 * SOW Section 7: Supported Payment Statuses
 * Pending, Successful, Failed, Cancelled, Refunded, Partially Refunded
 */
function eventpass_get_payment_statuses() {
    return [
        'pending'            => __('Pending', 'eventpass-core'),
        'successful'         => __('Successful', 'eventpass-core'),
        'failed'             => __('Failed', 'eventpass-core'),
        'cancelled'          => __('Cancelled', 'eventpass-core'),
        'refunded'           => __('Refunded', 'eventpass-core'),
        'partially_refunded' => __('Partially Refunded', 'eventpass-core'),
    ];
}

function eventpass_ep_order_custom_column($column, $post_id) {
    switch ($column) {
        case 'order_number':
            $num = get_post_meta($post_id, '_ep_order_number', true) ?: ('EP-' . $post_id);
            echo '<strong>' . esc_html($num) . '</strong>';
            break;

        case 'order_customer':
            $name  = get_post_meta($post_id, '_ep_order_customer_name', true) ?: 'Guest';
            $email = get_post_meta($post_id, '_ep_order_customer_email', true);
            echo '<strong>' . esc_html($name) . '</strong><br><small style="color:#64748B;">' . esc_html($email) . '</small>';
            break;

        case 'order_event':
            $event_id = get_post_meta($post_id, '_ep_order_event_id', true);
            if ($event_id && ($event = get_post($event_id))) {
                echo '<a href="' . esc_url(get_edit_post_link($event_id)) . '"><strong>' . esc_html($event->post_title) . '</strong></a>';
            } else {
                echo '<span style="color:#94A3B8;">Event #' . intval($event_id) . '</span>';
            }
            break;

        case 'order_total':
            $total = get_post_meta($post_id, '_ep_order_total', true);
            echo '<strong style="color:#0B1B3D;">N$ ' . number_format((float)$total, 2) . '</strong>';
            break;

        case 'order_payment':
            $status = get_post_meta($post_id, '_ep_order_payment_status', true) ?: 'pending';
            $method = get_post_meta($post_id, '_ep_order_payment_method', true) ?: 'finatic';
            if ($status === 'completed' || $status === 'successful') {
                echo '<span style="background:#ECFDF5; color:#065F46; padding:2px 8px; border-radius:999px; font-weight:700; font-size:11px;">✓ SUCCESSFUL (' . esc_html(strtoupper($method)) . ')</span>';
            } elseif ($status === 'refunded') {
                echo '<span style="background:#FEE2E2; color:#991B1B; padding:2px 8px; border-radius:999px; font-weight:700; font-size:11px;">✕ REFUNDED</span>';
            } elseif ($status === 'partially_refunded') {
                $ref_amt = floatval(get_post_meta($post_id, '_ep_order_refunded_amount', true));
                echo '<span style="background:#EEF2FF; color:#4338CA; padding:2px 8px; border-radius:999px; font-weight:700; font-size:11px;">↩ PARTIALLY REFUNDED (N$ ' . number_format($ref_amt, 2) . ')</span>';
            } elseif ($status === 'failed' || $status === 'declined') {
                echo '<span style="background:#FEF2F2; color:#DC2626; padding:2px 8px; border-radius:999px; font-weight:700; font-size:11px;">✕ FAILED</span>';
            } elseif ($status === 'cancelled') {
                echo '<span style="background:#F1F5F9; color:#475569; padding:2px 8px; border-radius:999px; font-weight:700; font-size:11px;">⊘ CANCELLED</span>';
            } else {
                echo '<span style="background:#FFFBEB; color:#92400E; padding:2px 8px; border-radius:999px; font-weight:700; font-size:11px;">⏳ PENDING</span>';
            }
            break;

        case 'order_tickets':
            $tickets = get_post_meta($post_id, '_ep_order_tickets', true);
            $count = is_array($tickets) ? count($tickets) : 0;
            echo '<strong>' . intval($count) . ' pass(es)</strong>';
            break;
    }
}
add_action('manage_ep_order_posts_custom_column', 'eventpass_ep_order_custom_column', 10, 2);

/**
 * Create a new booking order and reserve inventory atomically
 *
 * @param array $args
 * @return int|WP_Error Order post ID on success
 */
function eventpass_create_order($args) {
    $event_id       = intval($args['event_id'] ?? 0);
    $items          = $args['items'] ?? []; // Array of ['tier_id' => ..., 'qty' => ...]
    $customer_name  = sanitize_text_field(trim($args['customer_name'] ?? ''));
    $customer_email = sanitize_email(trim($args['customer_email'] ?? ''));
    $customer_phone = sanitize_text_field(trim($args['customer_phone'] ?? ''));
    $user_id            = intval($args['user_id'] ?? get_current_user_id());
    $payment_method     = sanitize_key($args['payment_method'] ?? 'finatic');
    $ticket_dates       = is_array($args['ticket_dates'] ?? null) ? $args['ticket_dates'] : [];
    $ticket_start_dates = is_array($args['ticket_start_dates'] ?? null) ? $args['ticket_start_dates'] : $ticket_dates;
    $ticket_end_dates   = is_array($args['ticket_end_dates'] ?? null) ? $args['ticket_end_dates'] : $ticket_start_dates;

    if (!$event_id || !get_post($event_id)) {
        return new WP_Error('invalid_event', __('Invalid event ID provided for booking.', 'eventpass-core'));
    }

    if (function_exists('eventpass_is_non_ticketed_event') && eventpass_is_non_ticketed_event($event_id)) {
        return new WP_Error('non_ticketed_event', __('This is a free non-ticketed public event. No booking or ticket purchase is required.', 'eventpass-core'));
    }

    if (function_exists('eventpass_get_event_booking_availability')) {
        $avail = eventpass_get_event_booking_availability($event_id);
        if (empty($avail['allowed'])) {
            return new WP_Error($avail['code'] ?: 'booking_unavailable', $avail['message'] ?: __('Ticket booking is currently unavailable for this event.', 'eventpass-core'));
        }
    }

    if (empty($customer_name) || empty($customer_email)) {
        return new WP_Error('missing_contact', __('Customer full name and email are required.', 'eventpass-core'));
    }

    if (empty($items) || !is_array($items)) {
        return new WP_Error('empty_cart', __('No ticket tiers selected for checkout.', 'eventpass-core'));
    }

    // Retrieve active tiers for pricing and validation
    $db_tiers = eventpass_get_event_tiers($event_id);
    $tiers_by_id = [];
    foreach ($db_tiers as $t) {
        $t_id = $t['id'] ?? '';
        if ($t_id) $tiers_by_id[$t_id] = $t;
    }

    $processed_items = [];
    $subtotal = 0.0;
    $reserved_tracking = [];

    // 1. Validate availability and reserve atomically
    foreach ($items as $req_tier_id => $req_qty) {
        $qty = intval($req_qty);
        if ($qty <= 0) continue;

        if (!isset($tiers_by_id[$req_tier_id])) {
            // Roll back any already reserved tiers
            foreach ($reserved_tracking as $r_id => $r_qty) {
                eventpass_release_tickets($event_id, $r_id, $r_qty);
            }
            return new WP_Error('invalid_tier', sprintf(__('Requested ticket tier "%s" does not exist.', 'eventpass-core'), esc_html($req_tier_id)));
        }

        $tier_info = $tiers_by_id[$req_tier_id];
        $unit_price = floatval($tier_info['price'] ?? 0);
        $allow_free_event = get_post_meta($event_id, '_ep_allow_free_ticketed', true) === '1';
        $is_explicit_free = !empty($tier_info['is_free']) || $allow_free_event;
        if ($unit_price <= 0 && !$is_explicit_free) {
            foreach ($reserved_tracking as $r_id => $r_qty) {
                eventpass_release_tickets($event_id, $r_id, $r_qty);
            }
            return new WP_Error('invalid_tier_price', __('Ticket pricing is not finalized for this tier (N$ 0.00 bookings are disabled).', 'eventpass-core'));
        }

        $res = eventpass_reserve_tickets($event_id, $req_tier_id, $qty);
        if (is_wp_error($res)) {
            // Roll back previous reservations
            foreach ($reserved_tracking as $r_id => $r_qty) {
                eventpass_release_tickets($event_id, $r_id, $r_qty);
            }
            return $res;
        }

        $pass_type = class_exists('TicketPassType')
            ? TicketPassType::normalize($tier_info['pass_type'] ?? '')
            : 'single_day';
        $event_range = function_exists('eventpass_get_event_date_range')
            ? eventpass_get_event_date_range($event_id)
            : ['start_date' => get_post_meta($event_id, '_ep_event_date', true), 'end_date' => get_post_meta($event_id, '_ep_event_date', true), 'is_multi_day' => false, 'days' => []];

        $selected_date     = '';
        $selected_end_date = '';
        $selected_days     = 1;
        if ($pass_type === 'single_day') {
            if (!empty($event_range['is_multi_day'])) {
                $req_start = sanitize_text_field(trim((string) ($ticket_start_dates[$req_tier_id] ?? '')));
                $req_end   = sanitize_text_field(trim((string) ($ticket_end_dates[$req_tier_id] ?? $req_start)));
                if ($req_end === '') {
                    $req_end = $req_start;
                }
                if (
                    $req_start === '' ||
                    !in_array($req_start, $event_range['days'], true) ||
                    !in_array($req_end, $event_range['days'], true) ||
                    $req_end < $req_start
                ) {
                    eventpass_release_tickets($event_id, $req_tier_id, $qty);
                    foreach ($reserved_tracking as $r_id => $r_qty) {
                        eventpass_release_tickets($event_id, $r_id, $r_qty);
                    }
                    return new WP_Error(
                        'invalid_ticket_date',
                        sprintf(
                            __('Please select a valid Start and End date (%s to %s) for "%s".', 'eventpass-core'),
                            esc_html($event_range['start_date']),
                            esc_html($event_range['end_date']),
                            esc_html($tier_info['name'] ?? $req_tier_id)
                        )
                    );
                }
                $selected_date     = $req_start;
                $selected_end_date = $req_end;
                $selected_days     = function_exists('eventpass_count_days_in_range')
                    ? eventpass_count_days_in_range($selected_date, $selected_end_date)
                    : 1;
            } else {
                $selected_date     = $event_range['start_date'] ?: '';
                $selected_end_date = $selected_date;
                $selected_days     = 1;
            }
        }

        $effective_unit_price = round($unit_price * $selected_days, 2);
        $reserved_tracking[$req_tier_id] = $qty;
        $line_total = $effective_unit_price * $qty;
        $subtotal += $line_total;

        $processed_items[] = [
            'tier_id'           => $req_tier_id,
            'tier_name'         => $tier_info['name'] ?? 'General Admission',
            'unit_price'        => $effective_unit_price,
            'base_unit_price'   => $unit_price,
            'quantity'          => $qty,
            'total'             => $line_total,
            'pass_type'         => $pass_type,
            'selected_date'     => $selected_date,
            'selected_end_date' => $selected_end_date,
            'selected_days'     => $selected_days,
        ];
    }

    if (empty($processed_items)) {
        return new WP_Error('zero_quantity', __('Total ticket quantity must be at least 1.', 'eventpass-core'));
    }

    // 2. Financial Calculations
    $vat_rate = 0.0; // VAT removed from ticket prices
    $vat_amount = 0.0;
    $total_amount = round($subtotal, 2);

    // Commission Engine (Default 5% per client requirements)
    $comm_rate = class_exists('EventPass_Commission_Engine') ? EventPass_Commission_Engine::get_platform_commission_rate($event_id) : 5.0;
    $comm_amount = round($subtotal * ($comm_rate / 100), 2);
    $net_payout = $subtotal - $comm_amount;

    // 3. Create Order Record
    $order_num = 'EP-2026-' . wp_rand(1000, 9999);
    $order_id = wp_insert_post([
        'post_title'   => sprintf('Order #%s - %s', $order_num, $customer_name),
        'post_type'    => 'ep_order',
        'post_status'  => 'pending',
    ]);

    if (!$order_id || is_wp_error($order_id)) {
        // Rollback reservations
        foreach ($reserved_tracking as $r_id => $r_qty) {
            eventpass_release_tickets($event_id, $r_id, $r_qty);
        }
        return new WP_Error('order_creation_failed', __('Failed to create order record in database.', 'eventpass-core'));
    }

    // 4. Save Order Metadata
    update_post_meta($order_id, '_ep_order_number', $order_num);
    update_post_meta($order_id, '_ep_order_event_id', $event_id);
    update_post_meta($order_id, '_ep_order_user_id', $user_id);
    update_post_meta($order_id, '_ep_order_customer_name', $customer_name);
    update_post_meta($order_id, '_ep_order_customer_email', $customer_email);
    update_post_meta($order_id, '_ep_order_customer_phone', $customer_phone);
    update_post_meta($order_id, '_ep_order_items', $processed_items);
    update_post_meta($order_id, '_ep_order_subtotal', $subtotal);
    update_post_meta($order_id, '_ep_order_vat', $vat_amount);
    update_post_meta($order_id, '_ep_order_total', $total_amount);
    update_post_meta($order_id, '_ep_order_payment_method', $payment_method);
    update_post_meta($order_id, '_ep_order_payment_status', OrderStatus::PENDING);
    update_post_meta($order_id, '_ep_order_commission_rate', $comm_rate);
    update_post_meta($order_id, '_ep_order_commission_amount', $comm_amount);
    update_post_meta($order_id, '_ep_order_net_payout', $net_payout);
    update_post_meta($order_id, '_ep_order_created_at', current_time('mysql'));

    return $order_id;
}

/**
 * Process payment and issue digital tickets upon verification
 *
 * @param int    $order_id
 * @param string $payment_method
 * @param array  $gateway_payload
 * @return array|WP_Error Array with order data and issued ticket tokens
 */
function eventpass_complete_order($order_id, $payment_method = 'finatic', $gateway_payload = []) {
    $order_id = intval($order_id);
    $order = get_post($order_id);
    if (!$order || $order->post_type !== 'ep_order') {
        return new WP_Error('invalid_order', __('Order record not found.', 'eventpass-core'));
    }

    $current_status = get_post_meta($order_id, '_ep_order_payment_status', true);
    if (OrderStatus::isPaid($current_status)) {
        return [
            'order_id'     => $order_id,
            'order_number' => get_post_meta($order_id, '_ep_order_number', true),
            'tickets'      => get_post_meta($order_id, '_ep_order_tickets', true),
            'status'       => 'already_completed'
        ];
    }

    $event_id       = intval(get_post_meta($order_id, '_ep_order_event_id', true));
    $user_id        = intval(get_post_meta($order_id, '_ep_order_user_id', true));
    $customer_name  = get_post_meta($order_id, '_ep_order_customer_name', true);
    $customer_email = get_post_meta($order_id, '_ep_order_customer_email', true);
    $customer_phone = get_post_meta($order_id, '_ep_order_customer_phone', true);
    $items          = get_post_meta($order_id, '_ep_order_items', true);

    // Generate cryptographic transaction reference
    $txn_hash = strtoupper(substr(md5(uniqid(wp_rand(), true)), 0, 8));
    $txn_id = "TXN-EP-NAM-{$txn_hash}";

    // Update order status
    wp_update_post([
        'ID'          => $order_id,
        'post_status' => 'publish',
    ]);
    update_post_meta($order_id, '_ep_order_payment_status', OrderStatus::COMPLETED);
    update_post_meta($order_id, '_ep_order_payment_method', $payment_method);
    update_post_meta($order_id, '_ep_order_txn_id', $txn_id);
    update_post_meta($order_id, '_ep_order_paid_at', current_time('mysql'));

    // Calculate & preserve commission stamped on every successful ticket sale
    $existing_comm = get_post_meta($order_id, '_ep_order_commission_amount', true);
    if ($existing_comm === '' || !is_numeric($existing_comm)) {
        $order_subtotal = floatval(get_post_meta($order_id, '_ep_order_subtotal', true) ?: get_post_meta($order_id, '_ep_order_total', true));
        $comm_rate = class_exists('EventPass_Commission_Engine') ? EventPass_Commission_Engine::get_platform_commission_rate($event_id) : 5.0;
        $comm_amount = round($order_subtotal * ($comm_rate / 100), 2);
        $net_payout = $order_subtotal - $comm_amount;
        update_post_meta($order_id, '_ep_order_commission_rate', $comm_rate);
        update_post_meta($order_id, '_ep_order_commission_amount', $comm_amount);
        update_post_meta($order_id, '_ep_order_net_payout', $net_payout);
    }

    // Issue authentic digital passes
    $issued_tickets = [];
    if (is_array($items)) {
        foreach ($items as $item) {
            $tier_id       = $item['tier_id'] ?? 'general';
            $tier_name     = $item['tier_name'] ?? 'General Admission';
            $unit_price    = floatval($item['unit_price'] ?? 0);
            $qty           = intval($item['quantity'] ?? 1);
            $pass_type         = class_exists('TicketPassType') ? TicketPassType::normalize($item['pass_type'] ?? '') : 'single_day';
            $selected_date     = sanitize_text_field($item['selected_date'] ?? '');
            $selected_end_date = sanitize_text_field($item['selected_end_date'] ?? $selected_date);
            $selected_days     = max(1, intval($item['selected_days'] ?? 1));

            for ($i = 0; $i < $qty; $i++) {
                // Generate token
                $hex = strtoupper(substr(md5(uniqid(wp_rand(), true)), 0, 6));
                $prefix = strtoupper(preg_replace('/[^A-Z]/', '', substr($tier_name, 0, 3)));
                if (empty($prefix)) $prefix = 'GEN';
                $token = "EP-NAM-{$prefix}-{$hex}";

                $ticket_post_id = wp_insert_post([
                    'post_title'   => "{$token} - " . get_the_title($event_id),
                    'post_type'    => 'ep_ticket',
                    'post_status'  => 'publish',
                ]);

                if ($ticket_post_id && !is_wp_error($ticket_post_id)) {
                    update_post_meta($ticket_post_id, '_ep_ticket_order_id', $order_id);
                    update_post_meta($ticket_post_id, '_ep_order_id', $order_id);
                    update_post_meta($ticket_post_id, '_ep_ticket_event_id', $event_id);
                    update_post_meta($ticket_post_id, '_ep_event_id', $event_id);
                    update_post_meta($ticket_post_id, '_ep_ticket_tier', $tier_name);
                    update_post_meta($ticket_post_id, '_ep_tier', $tier_name);
                    update_post_meta($ticket_post_id, '_ep_ticket_tier_key', $tier_id);
                    update_post_meta($ticket_post_id, '_ep_ticket_price', $unit_price);
                    update_post_meta($ticket_post_id, '_ep_ticket_user_id', $user_id);
                    update_post_meta($ticket_post_id, '_ep_ticket_holder', $customer_name);
                    update_post_meta($ticket_post_id, '_ep_holder_name', $customer_name);
                    update_post_meta($ticket_post_id, '_ep_ticket_email', $customer_email);
                    update_post_meta($ticket_post_id, '_ep_ticket_phone', $customer_phone);
                    update_post_meta($ticket_post_id, '_ep_ticket_token', $token);
                    update_post_meta($ticket_post_id, '_ep_ticket_status', TicketStatus::VALID);
                    update_post_meta($ticket_post_id, '_ep_status', TicketStatus::VALID);
                    update_post_meta($ticket_post_id, '_ep_ticket_pass_type', $pass_type);
                    update_post_meta($ticket_post_id, '_ep_ticket_valid_date', $selected_date);
                    update_post_meta($ticket_post_id, '_ep_ticket_valid_end_date', $selected_end_date);
                    update_post_meta($ticket_post_id, '_ep_ticket_valid_days', $selected_days);
                    update_post_meta($ticket_post_id, '_ep_ticket_checkin_dates', []);
                    update_post_meta($ticket_post_id, '_ep_ticket_issued_at', current_time('mysql'));

                    $issued_tickets[] = [
                        'ticket_id'      => $ticket_post_id,
                        'token'          => $token,
                        'tier'           => $tier_name,
                        'price'          => $unit_price,
                        'holder'         => $customer_name,
                        'pass_type'      => $pass_type,
                        'valid_date'     => $selected_date,
                        'valid_end_date' => $selected_end_date,
                        'valid_days'     => $selected_days,
                    ];
                }
            }
        }
    }

    update_post_meta($order_id, '_ep_order_tickets', $issued_tickets);

    // Trigger action for email notifications and webhooks
    do_action('eventpass_order_completed', $order_id, $issued_tickets);

    return [
        'order_id'     => $order_id,
        'order_number' => get_post_meta($order_id, '_ep_order_number', true),
        'txn_id'       => $txn_id,
        'total'        => get_post_meta($order_id, '_ep_order_total', true),
        'tickets'      => $issued_tickets,
        'status'       => OrderStatus::COMPLETED
    ];
}

/**
 * Cancel order and release reserved tickets back to inventory
 */
function eventpass_cancel_order($order_id) {
    $order_id = intval($order_id);
    $order = get_post($order_id);
    if (!$order || $order->post_type !== 'ep_order') {
        return false;
    }

    $event_id = intval(get_post_meta($order_id, '_ep_order_event_id', true));
    $items = get_post_meta($order_id, '_ep_order_items', true);

    if (is_array($items)) {
        foreach ($items as $item) {
            $tier_id = $item['tier_id'] ?? '';
            $qty = intval($item['quantity'] ?? 0);
            if ($tier_id && $qty > 0) {
                eventpass_release_tickets($event_id, $tier_id, $qty);
            }
        }
    }

    wp_update_post([
        'ID'          => $order_id,
        'post_status' => 'draft',
    ]);
    update_post_meta($order_id, '_ep_order_payment_status', OrderStatus::CANCELLED);

    return true;
}

/**
 * Retrieve EventPass Namibia EFT bank account details (editable in Admin Dashboard)
 * Seeded from the official Nedbank Namibia Bank Confirmation Letter.
 *
 * @return array
 */
function eventpass_get_eft_bank_details() {
    $defaults = [
        'bank_name'      => 'Nedbank Namibia Limited',
        'account_name'   => 'VIVRI INVESTMENT CC',
        'account_type'   => 'BUSINESS ACCOUNT',
        'account_number' => '11990742288',
        'branch_name'    => 'INDEPENDENCE',
        'branch_code'    => '461038',
        'swift_code'     => 'NEDSNANX',
        'proof_email'    => 'sales@eventpass.com.na',
    ];
    $saved = get_option('ep_eft_bank_details', []);
    if (!is_array($saved)) {
        $saved = [];
    }
    return wp_parse_args(array_filter($saved, function ($v) {
        return $v !== '' && $v !== null;
    }), $defaults);
}

/**
 * Validate and normalize an EFT transaction reference.
 * Enforces UPPERCASE English letters (A-Z) and numbers (0-9) only, and prevents duplicates.
 *
 * @return array{valid: bool, normalized: string, error: string}
 */
function eventpass_validate_eft_reference(string $raw_ref, int $exclude_order_id = 0): array {
    global $wpdb;

    $normalized = strtoupper(trim($raw_ref));
    if ($normalized === '') {
        return ['valid' => false, 'normalized' => '', 'error' => 'Please enter a valid EFT transaction reference (4-30 alphanumeric characters).'];
    }

    if (!preg_match('/^[A-Z0-9]{4,30}$/', $normalized)) {
        return ['valid' => false, 'normalized' => '', 'error' => 'EFT reference must contain only uppercase English letters (A-Z) and numbers (0-9), 4-30 characters, with no spaces or special characters.'];
    }

    $dup_id = intval($wpdb->get_var($wpdb->prepare(
        "SELECT pm.post_id
         FROM {$wpdb->postmeta} pm
         INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
         LEFT JOIN {$wpdb->postmeta} pm_st ON pm_st.post_id = p.ID AND pm_st.meta_key = '_ep_order_payment_status'
         WHERE p.post_type = 'ep_order'
           AND pm.post_id != %d
           AND pm.meta_key IN ('_ep_eft_customer_ref', '_ep_eft_admin_ref')
           AND UPPER(pm.meta_value) = %s
           AND COALESCE(pm_st.meta_value, 'pending') != 'cancelled'
         LIMIT 1",
        $exclude_order_id,
        $normalized
    )));

    if ($dup_id > 0) {
        $dup_ord_num = get_post_meta($dup_id, '_ep_order_number', true) ?: ('EP-' . $dup_id);
        return [
            'valid'      => false,
            'normalized' => $normalized,
            'error'      => sprintf('EFT reference "%s" has already been used on booking %s. Duplicate references are not allowed.', $normalized, $dup_ord_num),
        ];
    }

    return ['valid' => true, 'normalized' => $normalized, 'error' => ''];
}
