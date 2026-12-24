<?php
/**
 * Event Gate Check-In & Scanner API Engine
 *
 * @package EventPass_Namibia
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Helper: Check whether a user holds an active scanner-capable role
 * (Administrator, Approved Organiser, or Assigned Gate Staff).
 */
function eventpass_user_can_access_scanner($user = null) {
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
    $is_organiser = in_array('event_organiser', $roles, true)
        || in_array('ep_organiser', $roles, true)
        || user_can($user, 'edit_ep_events');
    $org_status = get_user_meta($user->ID, '_ep_organiser_status', true);

    if ($is_organiser && !in_array($org_status, OrganiserStatus::blockedStatuses(), true)) {
        return true;
    }

    $is_gate_staff = in_array('event_gate_staff', $roles, true) || user_can($user, 'scan_event_tickets');
    $staff_status  = get_user_meta($user->ID, '_ep_staff_status', true);
    if ($is_gate_staff && !in_array($staff_status, StaffStatus::blockedStatuses(), true)) {
        return true;
    }

    return false;
}

/**
 * Helper: Retrieve event IDs assigned to a Gate Staff user.
 */
function eventpass_get_staff_assigned_event_ids($user_id) {
    $raw = get_user_meta(intval($user_id), '_ep_assigned_event_ids', true);
    if (is_string($raw) && $raw !== '') {
        $raw = array_map('trim', explode(',', $raw));
    }
    if (!is_array($raw)) {
        return [];
    }
    return array_values(array_unique(array_filter(array_map('intval', $raw), function ($id) {
        return $id > 0;
    })));
}

/**
 * Helper: Verify whether current user is authorized to scan/view a specific event.
 */
function eventpass_user_can_scan_event($event_id, $user = null) {
    if (!$user) {
        if (!is_user_logged_in()) {
            return new WP_Error('rest_forbidden', __('Authentication required for Gate Scanner access.', 'eventpass-core'), ['status' => 401]);
        }
        $user = wp_get_current_user();
    }

    if (!$user || !$user->exists()) {
        return new WP_Error('rest_forbidden', __('Authentication required for Gate Scanner access.', 'eventpass-core'), ['status' => 401]);
    }

    if (user_can($user, 'manage_options')) {
        return true;
    }

    $roles        = (array) $user->roles;
    $is_organiser = in_array('event_organiser', $roles, true)
        || in_array('ep_organiser', $roles, true)
        || user_can($user, 'edit_ep_events');
    $org_status   = get_user_meta($user->ID, '_ep_organiser_status', true);

    $is_gate_staff = in_array('event_gate_staff', $roles, true) || user_can($user, 'scan_event_tickets');
    $staff_status  = get_user_meta($user->ID, '_ep_staff_status', true);

    $active_org   = $is_organiser && !in_array($org_status, OrganiserStatus::blockedStatuses(), true);
    $active_staff = $is_gate_staff && !in_array($staff_status, StaffStatus::blockedStatuses(), true);

    if (!$active_org && !$active_staff) {
        return new WP_Error('rest_forbidden', __('Approved Organiser, Gate Staff, or Admin permissions required.', 'eventpass-core'), ['status' => 403]);
    }

    $event_id = intval($event_id);
    if ($event_id <= 0 || get_post_type($event_id) !== 'ep_event') {
        return new WP_Error('rest_forbidden', __('A valid event_id is required for Gate Scanner access.', 'eventpass-core'), ['status' => 403]);
    }

    if ($active_org && intval(get_post_field('post_author', $event_id)) === $user->ID) {
        return true;
    }

    if ($active_staff) {
        $assigned_ids = eventpass_get_staff_assigned_event_ids($user->ID);
        if (in_array($event_id, $assigned_ids, true)) {
            return true;
        }
    }

    return new WP_Error('rest_forbidden', __('You can only manage gate check-in for your own or assigned events.', 'eventpass-core'), ['status' => 403]);
}

/**
 * RBAC permission callback for Gate Scanner & Attendee Roster endpoints (SOW Section 9).
 */
function eventpass_scanner_permission_check(WP_REST_Request $request) {
    return eventpass_user_can_scan_event(intval($request->get_param('event_id')));
}

/**
 * Strict permission & CSRF nonce check for mutating /scan endpoint (POST only).
 */
function eventpass_scan_permission_check(WP_REST_Request $request) {
    $perm = eventpass_scanner_permission_check($request);
    if (is_wp_error($perm) || $perm !== true) {
        return $perm;
    }

    $nonce = $request->get_header('X-WP-Nonce') ?: $request->get_param('_wpnonce');
    if (empty($nonce) || !wp_verify_nonce($nonce, 'wp_rest')) {
        return new WP_Error('rest_cookie_invalid_nonce', __('Invalid or missing security nonce.', 'eventpass-core'), ['status' => 403]);
    }

    return true;
}

add_action('rest_api_init', function () {
    // Verification Endpoint (POST only with nonce & RBAC)
    register_rest_route('eventpass/v1', '/scan', [
        'methods'             => WP_REST_Server::CREATABLE,
        'callback'            => 'eventpass_rest_handle_scan',
        'permission_callback' => 'eventpass_scan_permission_check',
    ]);

    // Live Event Gate Statistics Endpoint
    register_rest_route('eventpass/v1', '/gate-stats', [
        'methods'             => ['GET', 'POST'],
        'callback'            => 'eventpass_rest_handle_gate_stats',
        'permission_callback' => 'eventpass_scanner_permission_check',
    ]);

    // Live Event Attendee Roster Endpoint (Sprint 3)
    register_rest_route('eventpass/v1', '/event-attendees', [
        'methods'             => ['GET'],
        'callback'            => 'eventpass_rest_handle_event_attendees',
        'permission_callback' => 'eventpass_scanner_permission_check',
    ]);
});

/**
 * Handle Live Attendee Roster Request
 */
function eventpass_rest_handle_event_attendees(WP_REST_Request $request) {
    $event_id = intval($request->get_param('event_id'));
    if ($event_id <= 0) {
        return new WP_REST_Response(['error' => 'Missing event_id', 'attendees' => []], 400);
    }

    $req_limit = intval($request->get_param('limit'));
    $limit     = ($req_limit > 0) ? min(1000, $req_limit) : 500;
    $paged     = max(1, intval($request->get_param('paged')));

    $tickets = get_posts([
        'post_type'              => 'ep_ticket',
        'post_status'            => 'publish',
        'posts_per_page'         => $limit,
        'paged'                  => $paged,
        'no_found_rows'          => true,
        'update_post_term_cache' => false,
        'meta_query'             => [
            'relation' => 'OR',
            [
                'key'     => '_ep_ticket_event_id',
                'value'   => $event_id,
                'compare' => '='
            ],
            [
                'key'     => '_ep_event_id',
                'value'   => $event_id,
                'compare' => '='
            ]
        ],
        'orderby'        => 'date',
        'order'          => 'DESC'
    ]);

    $attendees = [];
    foreach ($tickets as $t) {
        $token      = get_post_meta($t->ID, '_ep_ticket_token', true);
        $holder     = get_post_meta($t->ID, '_ep_ticket_holder', true) ?: get_post_meta($t->ID, '_ep_holder_name', true) ?: 'Attendee';
        $email      = get_post_meta($t->ID, '_ep_ticket_email', true);
        $phone      = get_post_meta($t->ID, '_ep_ticket_phone', true);
        $tier       = get_post_meta($t->ID, '_ep_ticket_tier', true) ?: get_post_meta($t->ID, '_ep_tier', true) ?: 'General';
        $status     = get_post_meta($t->ID, '_ep_ticket_status', true) ?: get_post_meta($t->ID, '_ep_status', true) ?: TicketStatus::VALID;
        $scanned_at    = get_post_meta($t->ID, '_ep_ticket_scanned_at', true) ?: get_post_meta($t->ID, '_ep_scanned_at', true);
        $scanned_by    = intval(get_post_meta($t->ID, '_ep_ticket_scanned_by', true));
        $order_id      = get_post_meta($t->ID, '_ep_ticket_order_id', true) ?: get_post_meta($t->ID, '_ep_order_id', true);
        $pass_type      = get_post_meta($t->ID, '_ep_ticket_pass_type', true) ?: 'single_day';
        $valid_date     = get_post_meta($t->ID, '_ep_ticket_valid_date', true) ?: '';
        $valid_end_date = get_post_meta($t->ID, '_ep_ticket_valid_end_date', true) ?: $valid_date;
        $valid_days     = intval(get_post_meta($t->ID, '_ep_ticket_valid_days', true) ?: 1);
        $checkin_dates = get_post_meta($t->ID, '_ep_ticket_checkin_dates', true);
        if (!is_array($checkin_dates)) {
            $checkin_dates = [];
        }

        $attendees[] = [
            'ticket_id'       => $t->ID,
            'token'           => $token,
            'holder'          => $holder,
            'email'           => $email,
            'phone'           => $phone,
            'tier'            => $tier,
            'pass_type'       => $pass_type,
            'pass_type_label' => class_exists('TicketPassType') ? TicketPassType::label($pass_type) : 'Single-Day Ticket',
            'valid_date'      => $valid_date,
            'valid_end_date'  => $valid_end_date,
            'valid_days'      => $valid_days,
            'checkin_dates'   => $checkin_dates,
            'status'          => $status,
            'status_label'    => TicketStatus::label($status),
            'scanned_at'      => $scanned_at,
            'scanned_by'      => $scanned_by,
            'order_id'        => $order_id,
            'issued_at'       => get_the_date('Y-m-d H:i', $t->ID)
        ];
    }

    return new WP_REST_Response([
        'event_id'  => $event_id,
        'count'     => count($attendees),
        'attendees' => $attendees
    ], 200);
}

/**
 * Handle Live Ticket Scan Request
 */
function eventpass_rest_handle_scan(WP_REST_Request $request) {
    $code     = strtoupper(sanitize_text_field(trim($request->get_param('code'))));
    $event_id = intval($request->get_param('event_id'));

    return new WP_REST_Response(eventpass_validate_ticket_scan($code, $event_id), 200);
}

/**
 * Core Ticket Verification Logic (Atomic / Race-Safe via InnoDB Transaction + GET_LOCK)
 */
function eventpass_validate_ticket_scan($code, $event_id = 0, $scan_date = '') {
    global $wpdb;

    $scan_date = trim((string) $scan_date);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $scan_date)) {
        $scan_date = current_time('Y-m-d');
    }

    if (!$code) {
        return [
            'status'   => 'error',
            'result'   => TicketStatus::INVALID,
            'title'    => 'EMPTY CODE',
            'message'  => 'Missing ticket reference code.',
            'severity' => 'danger'
        ];
    }

    // Direct indexed lookup for ticket post ID by token
    $ticket_id = intval($wpdb->get_var($wpdb->prepare(
        "SELECT p.ID FROM {$wpdb->posts} p
         INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
         WHERE p.post_type = 'ep_ticket'
           AND p.post_status = 'publish'
           AND pm.meta_key IN ('_ep_ticket_token', '_ep_token')
           AND pm.meta_value = %s
         LIMIT 1",
        $code
    )));

    if ($ticket_id <= 0) {
        return [
            'result'   => TicketStatus::INVALID,
            'title'    => 'INVALID TICKET',
            'message'  => sprintf('Code %s was not found in EventPass database.', esc_html($code)),
            'severity' => 'danger'
        ];
    }

    // Check Event Association & Ownership (defense-in-depth against cross-event scanning)
    $ticket_event_id = intval(get_post_meta($ticket_id, '_ep_ticket_event_id', true) ?: get_post_meta($ticket_id, '_ep_event_id', true));
    $auth_check = eventpass_user_can_scan_event($ticket_event_id);
    if (is_wp_error($auth_check) || $auth_check !== true) {
        return [
            'result'   => TicketStatus::FORBIDDEN,
            'title'    => 'UNAUTHORIZED EVENT ACCESS',
            'message'  => 'You are not authorized to scan tickets for this event.',
            'severity' => 'danger'
        ];
    }

    if ($event_id > 0 && $ticket_event_id > 0 && $ticket_event_id !== $event_id) {
        $actual_event_title = get_the_title($ticket_event_id) ?: "Event #{$ticket_event_id}";
        return [
            'result'   => TicketStatus::WRONG_EVENT,
            'title'    => 'WRONG EVENT ACCESS',
            'message'  => sprintf('This pass is registered for "%s", not the selected gate event.', esc_html($actual_event_title)),
            'severity' => 'warning'
        ];
    }

    $holder = get_post_meta($ticket_id, '_ep_ticket_holder', true) ?: (get_post_meta($ticket_id, '_ep_holder_name', true) ?: 'Guest');
    $tier   = get_post_meta($ticket_id, '_ep_ticket_tier', true) ?: (get_post_meta($ticket_id, '_ep_tier', true) ?: 'Standard');

    // Acquire per-ticket advisory lock + InnoDB row lock so simultaneous scans cannot double-admit
    $lock_name = "ep_scan_{$ticket_id}";
    $acquired  = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock_name));
    if ((string) $acquired !== '1') {
        return [
            'result'   => 'busy',
            'title'    => 'SCAN IN PROGRESS',
            'message'  => 'This ticket is currently being validated by another scanner. Please retry.',
            'severity' => 'warning'
        ];
    }

    $in_tx = false;
    try {
        $wpdb->query('START TRANSACTION');
        $in_tx = true;

        // Read authoritative status & multi-day metadata directly from InnoDB with FOR UPDATE lock (bypass WP object cache)
        $meta_rows = $wpdb->get_results($wpdb->prepare(
            "SELECT meta_id, meta_key, meta_value FROM {$wpdb->postmeta}
             WHERE post_id = %d
               AND meta_key IN ('_ep_ticket_status', '_ep_status', '_ep_ticket_scanned_at', '_ep_scanned_at', '_ep_ticket_pass_type', '_ep_ticket_valid_date', '_ep_ticket_valid_end_date', '_ep_ticket_checkin_dates')
             FOR UPDATE",
            $ticket_id
        ), ARRAY_A);

        $meta_map = [];
        foreach ($meta_rows as $r) {
            if (!isset($meta_map[$r['meta_key']])) {
                $meta_map[$r['meta_key']] = $r['meta_value'];
            }
        }

        $status = !empty($meta_map['_ep_ticket_status'])
            ? $meta_map['_ep_ticket_status']
            : (!empty($meta_map['_ep_status']) ? $meta_map['_ep_status'] : TicketStatus::VALID);

        if (TicketStatus::isVoided($status)) {
            $wpdb->query('ROLLBACK');
            $in_tx = false;
            return [
                'result'   => TicketStatus::CANCELLED,
                'title'    => 'TICKET CANCELLED / REFUNDED',
                'holder'   => $holder,
                'tier'     => $tier,
                'message'  => sprintf('This pass for %s was voided or refunded. Not valid for admission.', $holder),
                'severity' => 'danger'
            ];
        }

        $pass_type      = class_exists('TicketPassType') ? TicketPassType::normalize($meta_map['_ep_ticket_pass_type'] ?? '') : 'single_day';
        $valid_date     = trim((string) ($meta_map['_ep_ticket_valid_date'] ?? ''));
        $valid_end_date = trim((string) ($meta_map['_ep_ticket_valid_end_date'] ?? '')) ?: $valid_date;
        $checkin_dates = isset($meta_map['_ep_ticket_checkin_dates']) ? maybe_unserialize($meta_map['_ep_ticket_checkin_dates']) : [];
        if (!is_array($checkin_dates)) {
            $checkin_dates = [];
        }
        $event_range = function_exists('eventpass_get_event_date_range')
            ? eventpass_get_event_date_range($ticket_event_id)
            : ['start_date' => '', 'end_date' => '', 'is_multi_day' => false];

        $upsert_meta = function ($key, $val) use ($wpdb, $ticket_id) {
            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1",
                $ticket_id,
                $key
            ));
            if ($exists) {
                $wpdb->update($wpdb->postmeta, ['meta_value' => $val], ['meta_id' => $exists], ['%s'], ['%d']);
            } else {
                $wpdb->insert($wpdb->postmeta, ['post_id' => $ticket_id, 'meta_key' => $key, 'meta_value' => $val], ['%d', '%s', '%s']);
            }
        };

        if ($pass_type === 'all_days') {
            $s_date = $event_range['start_date'] ?? '';
            $e_date = $event_range['end_date'] ?? '';
            if ($s_date !== '' && $e_date !== '' && ($scan_date < $s_date || $scan_date > $e_date)) {
                $wpdb->query('ROLLBACK');
                $in_tx = false;
                return [
                    'result'   => TicketStatus::WRONG_DATE,
                    'title'    => 'NOT VALID FOR TODAY',
                    'holder'   => $holder,
                    'tier'     => $tier,
                    'message'  => sprintf('This All-Days Ticket is valid only from %s to %s (scan date: %s).', $s_date, $e_date, $scan_date),
                    'severity' => 'danger'
                ];
            }

            if (in_array($scan_date, $checkin_dates, true)) {
                $scanned_at = $meta_map['_ep_ticket_scanned_at'] ?? ($meta_map['_ep_scanned_at'] ?? '');
                $wpdb->query('ROLLBACK');
                $in_tx = false;
                return [
                    'result'     => TicketStatus::ALREADY_USED,
                    'title'      => strtoupper(TicketStatus::label(TicketStatus::ALREADY_USED)) . ' (DUPLICATE)',
                    'holder'     => $holder,
                    'tier'       => $tier,
                    'message'    => sprintf('All-Days Ticket for %s (%s) was already checked in on %s. DENY RE-ENTRY.', $holder, $tier, $scan_date),
                    'severity'   => 'warning',
                    'scanned_at' => $scanned_at
                ];
            }

            $time_str        = current_time('mysql');
            $scanner_id      = get_current_user_id();
            $checkin_dates[] = $scan_date;

            $upsert_meta('_ep_ticket_checkin_dates', maybe_serialize($checkin_dates));
            $upsert_meta('_ep_ticket_scanned_at', $time_str);
            $upsert_meta('_ep_scanned_at', $time_str);
            $upsert_meta('_ep_ticket_scanned_by', (string) $scanner_id);
            $upsert_meta('_ep_ticket_status', TicketStatus::VALID);
            $upsert_meta('_ep_status', TicketStatus::VALID);

            $wpdb->query('COMMIT');
            $in_tx = false;
            wp_cache_delete($ticket_id, 'post_meta');

            return [
                'result'        => TicketStatus::VALID,
                'title'         => 'ENTRY APPROVED (ALL-DAYS PASS)',
                'holder'        => $holder,
                'tier'          => $tier,
                'pass_type'     => $pass_type,
                'scan_date'     => $scan_date,
                'checkin_dates' => $checkin_dates,
                'message'       => sprintf('Welcome %s! All-Days pass validated for %s.', $holder, $scan_date),
                'severity'      => 'success',
                'approved_at'   => $time_str,
                'scanned_by'    => $scanner_id,
            ];
        }

        // Single-Day / Custom Date-Range Ticket validation (enforces selected date range on multi-day events; preserves legacy single-day behavior)
        $is_custom_range = (!empty($event_range['is_multi_day']) && $valid_date !== '' && $valid_end_date > $valid_date);
        if (!empty($event_range['is_multi_day']) && $valid_date !== '' && ($scan_date < $valid_date || $scan_date > $valid_end_date)) {
            $wpdb->query('ROLLBACK');
            $in_tx = false;
            $range_label = ($valid_end_date > $valid_date) ? "{$valid_date} to {$valid_end_date}" : $valid_date;
            return [
                'result'   => TicketStatus::WRONG_DATE,
                'title'    => 'NOT VALID FOR TODAY',
                'holder'   => $holder,
                'tier'     => $tier,
                'message'  => sprintf('This ticket is valid only for %s (scan date: %s).', $range_label, $scan_date),
                'severity' => 'danger'
            ];
        }

        if ((!$is_custom_range && TicketStatus::isCheckedIn($status)) || in_array($scan_date, $checkin_dates, true)) {
            $scanned_at = $meta_map['_ep_ticket_scanned_at'] ?? ($meta_map['_ep_scanned_at'] ?? '');
            $wpdb->query('ROLLBACK');
            $in_tx = false;
            return [
                'result'     => TicketStatus::ALREADY_USED,
                'title'      => strtoupper(TicketStatus::label(TicketStatus::ALREADY_USED)) . ' (DUPLICATE)',
                'holder'     => $holder,
                'tier'       => $tier,
                'message'    => sprintf('Ticket for %s (%s) was already checked in at %s. DENY ENTRY.', $holder, $tier, $scanned_at ?: 'earlier today'),
                'severity'   => 'warning',
                'scanned_at' => $scanned_at
            ];
        }

        if ($status === TicketStatus::VALID) {
            $time_str        = current_time('mysql');
            $scanner_id      = get_current_user_id();
            $checkin_dates[] = $scan_date;
            $next_status     = $is_custom_range ? TicketStatus::VALID : TicketStatus::ALREADY_USED;

            $upsert_meta('_ep_ticket_status', $next_status);
            $upsert_meta('_ep_status', $next_status);
            $upsert_meta('_ep_ticket_checkin_dates', maybe_serialize($checkin_dates));
            $upsert_meta('_ep_ticket_scanned_at', $time_str);
            $upsert_meta('_ep_scanned_at', $time_str);
            $upsert_meta('_ep_ticket_scanned_by', (string) $scanner_id);

            $wpdb->query('COMMIT');
            $in_tx = false;
            wp_cache_delete($ticket_id, 'post_meta');

            return [
                'result'        => TicketStatus::VALID,
                'title'         => 'ENTRY APPROVED',
                'holder'        => $holder,
                'tier'          => $tier,
                'pass_type'     => $pass_type,
                'scan_date'     => $scan_date,
                'checkin_dates' => $checkin_dates,
                'message'       => sprintf('Welcome %s! Ticket validated successfully.', $holder),
                'severity'      => 'success',
                'approved_at'   => $time_str,
                'scanned_by'    => $scanner_id,
            ];
        }

        $wpdb->query('ROLLBACK');
        $in_tx = false;
        return [
            'result'  => 'unknown',
            'message' => 'Unrecognized ticket state.'
        ];
    } finally {
        if ($in_tx) {
            $wpdb->query('ROLLBACK');
        }
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
    }
}

/**
 * Handle Live Gate Attendance Statistics
 */
function eventpass_rest_handle_gate_stats(WP_REST_Request $request) {
    $event_id = intval($request->get_param('event_id'));
    return new WP_REST_Response(eventpass_get_gate_attendance_stats($event_id), 200);
}

/**
 * Calculate gate statistics for an event (optimized SQL aggregation, avoids posts_per_page => -1)
 */
function eventpass_get_gate_attendance_stats($event_id = 0) {
    global $wpdb;
    $event_id = intval($event_id);

    if ($event_id > 0) {
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT COALESCE(pm_st.meta_value, pm_st_legacy.meta_value, 'valid') AS ticket_status,
                    CASE WHEN COALESCE(pm_sc.meta_value, '') <> '' THEN 1 ELSE 0 END AS has_scan,
                    COUNT(DISTINCT p.ID) AS cnt
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} pm_ev
                ON p.ID = pm_ev.post_id
               AND pm_ev.meta_key IN ('_ep_ticket_event_id', '_ep_event_id')
               AND pm_ev.meta_value = %d
             LEFT JOIN {$wpdb->postmeta} pm_st
                ON p.ID = pm_st.post_id AND pm_st.meta_key = '_ep_ticket_status'
             LEFT JOIN {$wpdb->postmeta} pm_st_legacy
                ON p.ID = pm_st_legacy.post_id AND pm_st_legacy.meta_key = '_ep_status'
             LEFT JOIN {$wpdb->postmeta} pm_sc
                ON p.ID = pm_sc.post_id AND pm_sc.meta_key = '_ep_ticket_scanned_at'
             WHERE p.post_type = 'ep_ticket' AND p.post_status = 'publish'
             GROUP BY ticket_status, has_scan",
            $event_id
        ), ARRAY_A);
    } else {
        $rows = $wpdb->get_results(
            "SELECT COALESCE(pm_st.meta_value, pm_st_legacy.meta_value, 'valid') AS ticket_status,
                    CASE WHEN COALESCE(pm_sc.meta_value, '') <> '' THEN 1 ELSE 0 END AS has_scan,
                    COUNT(DISTINCT p.ID) AS cnt
             FROM {$wpdb->posts} p
             LEFT JOIN {$wpdb->postmeta} pm_st
                ON p.ID = pm_st.post_id AND pm_st.meta_key = '_ep_ticket_status'
             LEFT JOIN {$wpdb->postmeta} pm_st_legacy
                ON p.ID = pm_st_legacy.post_id AND pm_st_legacy.meta_key = '_ep_status'
             LEFT JOIN {$wpdb->postmeta} pm_sc
                ON p.ID = pm_sc.post_id AND pm_sc.meta_key = '_ep_ticket_scanned_at'
             WHERE p.post_type = 'ep_ticket' AND p.post_status = 'publish'
             GROUP BY ticket_status, has_scan",
            ARRAY_A
        );
    }

    $total_sold = 0;
    $checked_in = 0;
    foreach ($rows as $row) {
        $cnt = intval($row['cnt']);
        $st  = $row['ticket_status'];
        if (!TicketStatus::isVoided($st)) {
            $total_sold += $cnt;
            if (TicketStatus::isCheckedIn($st) || intval($row['has_scan'] ?? 0) === 1) {
                $checked_in += $cnt;
            }
        }
    }

    $remaining = max(0, $total_sold - $checked_in);

    return [
        'event_id'   => $event_id,
        'total_sold' => $total_sold,
        'checked_in' => $checked_in,
        'remaining'  => $remaining,
    ];
}

// Authenticated AJAX Fallback Hook (POST + Nonce + Unified RBAC & Organiser Status + Event Ownership)
add_action('wp_ajax_eventpass_scan_ticket', function () {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        wp_send_json_error(['message' => 'Method not allowed'], 405);
    }
    $nonce = $_SERVER['HTTP_X_WP_NONCE'] ?? ($_POST['_wpnonce'] ?? '');
    if (empty($nonce) || !wp_verify_nonce($nonce, 'wp_rest')) {
        wp_send_json_error(['message' => 'Invalid security nonce'], 403);
    }

    $code     = strtoupper(sanitize_text_field($_POST['code'] ?? ''));
    $event_id = intval($_POST['event_id'] ?? 0);

    $perm = eventpass_user_can_scan_event($event_id);
    if (is_wp_error($perm) || $perm !== true) {
        $err_data = is_wp_error($perm) ? $perm->get_error_data() : [];
        $status   = is_array($err_data) && isset($err_data['status']) ? intval($err_data['status']) : 403;
        $msg      = is_wp_error($perm) ? $perm->get_error_message() : 'Unauthorized';
        wp_send_json_error(['message' => $msg], $status);
    }

    wp_send_json(eventpass_validate_ticket_scan($code, $event_id));
});
