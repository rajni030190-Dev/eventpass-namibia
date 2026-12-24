<?php
/**
 * Custom Post Types for Events and Applications
 *
 * @package EventPass_Namibia
 */

if (!defined('ABSPATH')) {
    exit;
}

function eventpass_register_cpts() {
    // 1. Event Custom Post Type
    $event_labels = [
        'name'               => _x('Events', 'post type general name', 'eventpass-core'),
        'singular_name'      => _x('Event', 'post type singular name', 'eventpass-core'),
        'menu_name'          => _x('EventPass Events', 'admin menu', 'eventpass-core'),
        'add_new'            => _x('Add New Event', 'event', 'eventpass-core'),
        'add_new_item'       => __('Add New Event', 'eventpass-core'),
        'edit_item'          => __('Edit Event', 'eventpass-core'),
        'new_item'           => __('New Event', 'eventpass-core'),
        'all_items'          => __('All Events', 'eventpass-core'),
        'view_item'          => __('View Event', 'eventpass-core'),
        'search_items'       => __('Search Events', 'eventpass-core'),
        'not_found'          => __('No events found', 'eventpass-core'),
    ];

    register_post_type('ep_event', [
        'labels'             => $event_labels,
        'public'             => true,
        'publicly_queryable' => true,
        'show_ui'            => true,
        'show_in_menu'       => true,
        'query_var'          => true,
        'rewrite'            => ['slug' => 'event', 'with_front' => false],
        'capability_type'    => 'post',
        'has_archive'        => 'events',
        'hierarchical'       => false,
        'menu_position'      => 5,
        'menu_icon'          => 'dashicons-tickets-alt',
        'supports'           => ['title', 'editor', 'thumbnail', 'excerpt', 'author', 'custom-fields'],
        'show_in_rest'       => true,
    ]);

    // 2. Organiser Application CPT (Private Admin Vetting)
    register_post_type('ep_organizer_app', [
        'labels'             => [
            'name'          => __('Organiser Applications', 'eventpass-core'),
            'singular_name' => __('Organiser Application', 'eventpass-core'),
        ],
        'public'             => false,
        'show_ui'            => true,
        'show_in_menu'       => 'edit.php?post_type=ep_event',
        'supports'           => ['title', 'custom-fields'],
    ]);
}
add_action('init', 'eventpass_register_cpts');

/**
 * Add custom columns to ep_event admin list
 */
function eventpass_ep_event_columns($columns) {
    $new_cols = [];
    foreach ($columns as $k => $v) {
        $new_cols[$k] = $v;
        if ($k === 'title') {
            $new_cols['event_category'] = __('Category', 'eventpass-core');
            $new_cols['event_date']     = __('Event Date', 'eventpass-core');
            $new_cols['event_venue']    = __('Venue & Town', 'eventpass-core');
            $new_cols['event_pricing']  = __('Tickets From', 'eventpass-core');
            $new_cols['event_capacity'] = __('Sold / Capacity', 'eventpass-core');
        }
    }
    return $new_cols;
}
add_filter('manage_ep_event_posts_columns', 'eventpass_ep_event_columns');

/**
 * Output custom column content for ep_event
 */
function eventpass_ep_event_custom_column($column, $post_id) {
    switch ($column) {
        case 'event_category':
            $terms = get_the_terms($post_id, 'ep_event_category');
            if (!empty($terms) && !is_wp_error($terms)) {
                $names = wp_list_pluck($terms, 'name');
                echo esc_html(implode(', ', $names));
            } else {
                echo '<span style="color:#94A3B8;">—</span>';
            }
            break;

        case 'event_date':
            $d = get_post_meta($post_id, '_ep_event_date', true);
            $t = get_post_meta($post_id, '_ep_event_time', true);
            echo '<strong>' . esc_html($d ?: 'Upcoming') . '</strong>';
            if ($t) {
                echo '<br><span style="font-size:0.8rem; color:#64748B;">' . esc_html($t) . '</span>';
            }
            break;

        case 'event_venue':
            $v = get_post_meta($post_id, '_ep_event_venue', true);
            $town = get_post_meta($post_id, '_ep_event_town', true);
            echo esc_html($v ?: 'TBA');
            if ($town) {
                echo '<br><span style="font-size:0.8rem; color:#0284C7; font-weight:600;">' . esc_html(ucfirst($town)) . '</span>';
            }
            break;

        case 'event_pricing':
            if (eventpass_is_non_ticketed_event($post_id)) {
                echo '<span style="background:#ECFDF5; color:#047857; padding:2px 8px; border-radius:999px; font-weight:700; font-size:11px;">FREE ENTRY</span>';
                break;
            }
            $min = get_post_meta($post_id, '_ep_min_price', true);
            if ($min !== '') {
                echo '<strong>N$ ' . number_format((float)$min, 2) . '</strong>';
            } else {
                echo '<span style="color:#94A3B8;">Free / TBA</span>';
            }
            break;

        case 'event_capacity':
            if (eventpass_is_non_ticketed_event($post_id)) {
                echo '<span style="color:#047857; font-weight:600; font-size:0.85rem;">Non-Ticketed</span>';
                break;
            }
            $tiers = get_post_meta($post_id, '_ep_ticket_tiers', true);
            if (is_array($tiers) && !empty($tiers)) {
                $total_cap = 0;
                $total_sold = 0;
                foreach ($tiers as $tier) {
                    $total_cap += intval($tier['total_quantity'] ?? 0);
                    $total_sold += intval($tier['sold_quantity'] ?? 0);
                }
                echo '<strong>' . number_format($total_sold) . '</strong> / ' . number_format($total_cap);
            } else {
                echo '<span style="color:#94A3B8;">No Tiers</span>';
            }
            break;
    }
}
add_action('manage_ep_event_posts_custom_column', 'eventpass_ep_event_custom_column', 10, 2);

/**
 * Helper: Return event type ('ticketed' or 'non_ticketed')
 */
function eventpass_get_event_type($event_id) {
    $type = get_post_meta(intval($event_id), '_ep_event_type', true);
    return ($type === 'non_ticketed') ? 'non_ticketed' : 'ticketed';
}

/**
 * Helper: Check whether an event is a non-ticketed free public event
 */
function eventpass_is_non_ticketed_event($event_id) {
    return eventpass_get_event_type($event_id) === 'non_ticketed';
}

/**
 * Helper: Dynamic list of approved Namibian towns and regions
 */
function eventpass_get_namibian_towns() {
    if (function_exists('eventpass_get_towns') && taxonomy_exists('ep_event_town')) {
        $towns = eventpass_get_towns(['status' => TownStatus::APPROVED]);
        if (!empty($towns)) {
            $map = [];
            foreach ($towns as $t) {
                $map[$t->slug] = $t->display_name;
            }
            return $map;
        }
    }

    $fallback = [];
    if (function_exists('eventpass_get_default_namibian_towns')) {
        foreach (eventpass_get_default_namibian_towns() as $slug => $info) {
            $fallback[$slug] = $info['region'] !== '' ? "{$info['name']} ({$info['region']})" : $info['name'];
        }
    }
    return $fallback;
}

/**
 * Safe one-time migration: ensure all existing ep_event records have _ep_event_type set
 */
function eventpass_maybe_migrate_event_types() {
    if (get_option('ep_event_type_migrated_v1')) {
        return;
    }

    $existing_events = get_posts([
        'post_type'      => 'ep_event',
        'post_status'    => 'any',
        'posts_per_page' => -1,
        'fields'         => 'ids',
        'meta_query'     => [
            [
                'key'     => '_ep_event_type',
                'compare' => 'NOT EXISTS',
            ],
        ],
    ]);

    foreach ($existing_events as $ev_id) {
        update_post_meta($ev_id, '_ep_event_type', 'ticketed');
    }

    update_option('ep_event_type_migrated_v1', '1', true);
}
add_action('init', 'eventpass_maybe_migrate_event_types', 20);

/**
 * Helper: Retrieve structured ticket tiers for an event
 */
function eventpass_get_event_tiers($event_id) {
    if (eventpass_is_non_ticketed_event($event_id)) {
        return [];
    }
    $tiers = get_post_meta($event_id, '_ep_ticket_tiers', true);
    if (!is_array($tiers)) {
        return [];
    }
    return $tiers;
}

/**
 * Helper: Retrieve minimum ticket price for an event
 */
function eventpass_get_min_ticket_price($event_id) {
    if (eventpass_is_non_ticketed_event($event_id)) {
        return 0.0;
    }
    $min = get_post_meta($event_id, '_ep_min_price', true);
    if ($min !== '') {
        return (float) $min;
    }
    $tiers = eventpass_get_event_tiers($event_id);
    if (empty($tiers)) {
        return 0.0;
    }
    $prices = [];
    foreach ($tiers as $tier) {
        $prices[] = (float) ($tier['price'] ?? 0);
    }
    $min_val = min($prices);
    update_post_meta($event_id, '_ep_min_price', $min_val);
    return $min_val;
}

/**
 * Helper: Determine whether a user is allowed to create/manage events (Admins & approved Organisers only).
 */
function eventpass_user_can_create_events($user = null): bool {
    if (!$user) {
        if (!is_user_logged_in()) {
            return false;
        }
        $user = wp_get_current_user();
    }
    if (!$user || !$user->exists()) {
        return false;
    }
    if (user_can($user, 'manage_options')) {
        return true;
    }
    $roles = (array) $user->roles;
    $is_org = in_array('event_organiser', $roles, true)
        || in_array('ep_organiser', $roles, true)
        || user_can($user, 'edit_ep_events');
    if (!$is_org) {
        return false;
    }
    $org_status = get_user_meta($user->ID, '_ep_organiser_status', true);
    $blocked = class_exists('OrganiserStatus') ? OrganiserStatus::blockedStatuses() : ['pending', 'rejected', 'suspended'];
    return !in_array($org_status, $blocked, true);
}

/**
 * Helper: Validate and normalize a Namibian (+264) phone number.
 * Rejects non-Namibian country codes (e.g. +91) and prevents duplicate +264 prefixes.
 *
 * @return array{valid: bool, normalized: string, error: string}
 */
function eventpass_normalize_namibia_phone(string $raw_phone): array {
    $trimmed = trim($raw_phone);
    if ($trimmed === '') {
        return ['valid' => true, 'normalized' => '', 'error' => ''];
    }

    // Reject characters other than digits, +, spaces, and dashes
    if (!preg_match('/^[\+0-9\s\-]+$/', $trimmed)) {
        return ['valid' => false, 'normalized' => '', 'error' => 'Phone number contains invalid characters. Use +264 followed by your 8-9 digit Namibian number.'];
    }

    $compact = preg_replace('/[\s\-]+/', '', $trimmed);

    // Reject any explicit non-Namibian country code (e.g. +91, +27, +1, +44)
    if (strpos($compact, '+') === 0 && strpos($compact, '+264') !== 0) {
        return ['valid' => false, 'normalized' => '', 'error' => 'Only Namibian phone numbers (+264) are supported. Other country codes are not permitted.'];
    }

    // Reject '+' appearing anywhere after the start (e.g. +264+264...)
    if (substr_count($compact, '+') > 1 || (strpos($compact, '+') !== false && strpos($compact, '+') > 0)) {
        return ['valid' => false, 'normalized' => '', 'error' => 'Duplicate or misplaced +264 country code is not allowed. Enter +264 once followed by your local number.'];
    }

    $digits = ltrim($compact, '+');

    // Reject duplicate 264264... prefix
    if (preg_match('/^264264/', $digits)) {
        return ['valid' => false, 'normalized' => '', 'error' => 'Duplicate +264 country code detected. Enter +264 once followed by your local number.'];
    }

    if (strpos($digits, '264') === 0) {
        $local = substr($digits, 3);
    } elseif (strpos($digits, '0') === 0) {
        $local = substr($digits, 1);
    } else {
        $local = $digits;
    }

    // Strip a single accidental leading 0 after +264 (e.g. +264 081...)
    if (strpos($local, '0') === 0 && strlen($local) >= 9) {
        $local = substr($local, 1);
    }

    if (!preg_match('/^[0-9]{8,9}$/', $local)) {
        return ['valid' => false, 'normalized' => '', 'error' => 'Please enter a valid Namibian phone number (+264 followed by 8 or 9 digits, e.g. +264 81 123 4567).'];
    }

    $formatted = strlen($local) === 9
        ? '+264 ' . substr($local, 0, 2) . ' ' . substr($local, 2, 3) . ' ' . substr($local, 5, 4)
        : '+264 ' . substr($local, 0, 2) . ' ' . substr($local, 2, 3) . ' ' . substr($local, 5, 3);

    return ['valid' => true, 'normalized' => $formatted, 'error' => ''];
}

/**
 * Helper: Check whether a ticketed event is currently open for booking/checkout.
 * Validates publish status, sales start date, sales closing date, event end date, and tier pricing.
 *
 * @return array{allowed: bool, code: string, message: string}
 */
function eventpass_get_event_booking_availability(int $event_id): array {
    $post = get_post($event_id);
    if (!$post || $post->post_type !== 'ep_event') {
        return ['allowed' => false, 'code' => 'invalid_event', 'message' => 'Event not found.'];
    }

    if (eventpass_is_non_ticketed_event($event_id)) {
        return ['allowed' => false, 'code' => 'non_ticketed', 'message' => 'Free public event — no ticket purchase or checkout required.'];
    }

    if ($post->post_status !== 'publish') {
        return ['allowed' => false, 'code' => 'not_published', 'message' => 'Ticket sales are not open because this event is not published yet.'];
    }

    $now = current_time('timestamp');

    // 1. Sales start date check
    $sales_start = trim((string) get_post_meta($event_id, '_ep_sales_start_date', true));
    if ($sales_start !== '') {
        $start_ts = strtotime($sales_start);
        if ($start_ts !== false && $now < $start_ts) {
            return [
                'allowed' => false,
                'code'    => 'sales_not_started',
                'message' => sprintf('Ticket sales have not opened yet. Sales open on %s CAT.', date('d M Y, H:i', $start_ts)),
            ];
        }
    }

    // 2. Sales closing date check
    $sales_close = trim((string) get_post_meta($event_id, '_ep_sales_closing_date', true));
    if ($sales_close !== '') {
        $close_ts = strtotime($sales_close);
        if ($close_ts !== false && $now > $close_ts) {
            return [
                'allowed' => false,
                'code'    => 'sales_closed',
                'message' => sprintf('Ticket sales closed on %s CAT.', date('d M Y, H:i', $close_ts)),
            ];
        }
    }

    // 3. Event date already passed check (end of event day / end time)
    $ev_date = trim((string) get_post_meta($event_id, '_ep_event_date', true));
    if ($ev_date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $ev_date)) {
        $end_time = trim((string) get_post_meta($event_id, '_ep_event_end_time', true));
        $cutoff_str = preg_match('/^\d{2}:\d{2}$/', $end_time) ? ($ev_date . ' ' . $end_time . ':00') : ($ev_date . ' 23:59:59');
        $cutoff_ts = strtotime($cutoff_str);
        if ($cutoff_ts !== false && $now > $cutoff_ts) {
            return [
                'allowed' => false,
                'code'    => 'event_ended',
                'message' => 'This event has already taken place. Ticket bookings are closed.',
            ];
        }
    }

    // 4. Tier & pricing sanity check (prevent unintended N$0 ticket bookings)
    $tiers = eventpass_get_event_tiers($event_id);
    if (empty($tiers)) {
        return [
            'allowed' => false,
            'code'    => 'no_tiers',
            'message' => 'Ticket tiers are not configured for this event yet.',
        ];
    }

    $allow_free_event = get_post_meta($event_id, '_ep_allow_free_ticketed', true) === '1';
    $has_bookable_tier = false;
    foreach ($tiers as $t) {
        $price = floatval($t['price'] ?? 0);
        $is_explicit_free = !empty($t['is_free']) || $allow_free_event;
        if ($price > 0 || $is_explicit_free) {
            $has_bookable_tier = true;
            break;
        }
    }
    if (!$has_bookable_tier) {
        return [
            'allowed' => false,
            'code'    => 'invalid_pricing',
            'message' => 'Ticket pricing has not been finalized for this event yet. Checkout is temporarily unavailable.',
        ];
    }

    return ['allowed' => true, 'code' => 'open', 'message' => ''];
}

/**
 * Validate event date format (YYYY-MM-DD) and prevent past dates when creating/rescheduling events.
 */
function eventpass_validate_event_date($date_str, $allow_past = false) {
    $date_str = trim((string) $date_str);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date_str, $m)) {
        return new WP_Error('invalid_event_date', 'Please enter a valid event date (YYYY-MM-DD).');
    }
    if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return new WP_Error('invalid_event_date', 'The selected event date is not a valid calendar date.');
    }
    $today = current_time('Y-m-d');
    if (!$allow_past && $date_str < $today) {
        return new WP_Error(
            'past_event_date',
            sprintf('Event date cannot be in the past. Please choose today (%s) or a future date.', $today)
        );
    }
    return true;
}

/**
 * Validate start and optional end date range for single-day or multi-day events.
 */
function eventpass_validate_event_date_range($start_date, $end_date = '', $allow_past = false) {
    $start_check = eventpass_validate_event_date($start_date, $allow_past);
    if (is_wp_error($start_check)) {
        return $start_check;
    }
    $start_str = trim((string) $start_date);
    $end_str   = trim((string) $end_date);
    if ($end_str === '') {
        return true;
    }
    $end_check = eventpass_validate_event_date($end_str, $allow_past);
    if (is_wp_error($end_check)) {
        return $end_check;
    }
    if ($end_str < $start_str) {
        return new WP_Error('invalid_date_range', 'Event end date cannot be earlier than the start date.');
    }
    return true;
}

/**
 * Return structured event date range metadata (supports legacy single-day and multi-day events).
 */
function eventpass_get_event_date_range($event_id) {
    $event_id   = intval($event_id);
    $start_date = trim((string) get_post_meta($event_id, '_ep_event_date', true));
    $end_date   = trim((string) get_post_meta($event_id, '_ep_event_end_date', true));

    if ($end_date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end_date) || ($start_date !== '' && $end_date < $start_date)) {
        $end_date = $start_date;
    }

    $days = [];
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $end_date)) {
        $curr = strtotime($start_date);
        $last = strtotime($end_date);
        $guard = 0;
        while ($curr !== false && $last !== false && $curr <= $last && $guard < 60) {
            $days[] = date('Y-m-d', $curr);
            $curr = strtotime('+1 day', $curr);
            $guard++;
        }
    }

    $is_multi_day = count($days) > 1;
    $display = $start_date ?: 'Upcoming 2026';
    if ($is_multi_day) {
        $display = sprintf('%s – %s (%d Days)', $start_date, $end_date, count($days));
    }

    return [
        'start_date'   => $start_date,
        'end_date'     => $end_date,
        'is_multi_day' => $is_multi_day,
        'days'         => $days,
        'display'      => $display,
    ];
}

/**
 * Count inclusive calendar days between two YYYY-MM-DD dates (minimum 1).
 */
function eventpass_count_days_in_range($start_date, $end_date = '') {
    $start_date = trim((string) $start_date);
    $end_date   = trim((string) $end_date) ?: $start_date;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start_date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end_date)) {
        return 1;
    }
    $s_ts = strtotime($start_date);
    $e_ts = strtotime($end_date);
    if ($s_ts === false || $e_ts === false || $e_ts < $s_ts) {
        return 1;
    }
    return max(1, intval(round(($e_ts - $s_ts) / 86400)) + 1);
}
