<?php
/**
 * Ticket Data Model & Anti-Overselling Engine
 *
 * @package EventPass_Namibia
 */

if (!defined('ABSPATH')) {
    exit;
}

function eventpass_register_ticket_cpt() {
    register_post_type('ep_ticket', [
        'labels'             => [
            'name'          => __('Digital Tickets', 'eventpass-core'),
            'singular_name' => __('Digital Ticket', 'eventpass-core'),
        ],
        'public'             => false,
        'show_ui'            => true,
        'show_in_menu'       => 'edit.php?post_type=ep_event',
        'supports'           => ['title', 'custom-fields'],
        'show_in_rest'       => false,
    ]);
}
add_action('init', 'eventpass_register_ticket_cpt');

/**
 * Execute an atomic, concurrency-safe mutation on an event's `_ep_ticket_tiers` meta.
 *
 * Uses a MySQL advisory lock (`GET_LOCK`) paired with an InnoDB `SELECT ... FOR UPDATE`
 * transaction so concurrent checkouts or cancellations for the same event are strictly
 * serialized and bypass stale WordPress object-cache reads.
 *
 * @param int      $event_id Event Post ID
 * @param string   $tier_key Tier key/index (e.g. 'general', 'vip', '0', 'early-bird')
 * @param callable $mutator  Receives (array &$tier) and returns true|WP_Error
 * @return true|WP_Error
 */
function eventpass_mutate_event_tiers($event_id, $tier_key, callable $mutator) {
    global $wpdb;

    $event_id = intval($event_id);
    if ($event_id <= 0) {
        return new WP_Error('invalid_event', __('Invalid event ID.', 'eventpass-core'));
    }

    if (function_exists('eventpass_is_non_ticketed_event') && eventpass_is_non_ticketed_event($event_id)) {
        return new WP_Error('non_ticketed_event', __('This is a free non-ticketed public event. No ticket reservation is required.', 'eventpass-core'));
    }

    $lock_name = "ep_inv_{$event_id}";
    $acquired  = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 10)', $lock_name));
    if ((string) $acquired !== '1') {
        return new WP_Error('inventory_lock_timeout', __('System busy processing another booking for this event. Please retry.', 'eventpass-core'));
    }

    $in_tx = false;
    try {
        $wpdb->query('START TRANSACTION');
        $in_tx = true;

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_ep_ticket_tiers' ORDER BY meta_id ASC LIMIT 1 FOR UPDATE",
            $event_id
        ));

        if (!$row) {
            $wpdb->query('ROLLBACK');
            $in_tx = false;
            return new WP_Error('invalid_tier', __('Requested ticket tier does not exist for this event.', 'eventpass-core'));
        }

        $tiers = maybe_unserialize($row->meta_value);
        if (!is_array($tiers) || empty($tiers)) {
            $wpdb->query('ROLLBACK');
            $in_tx = false;
            return new WP_Error('invalid_tier', __('Requested ticket tier does not exist for this event.', 'eventpass-core'));
        }

        // Locate target tier by direct key or by tier['id']
        $target_key = null;
        if (isset($tiers[$tier_key])) {
            $target_key = $tier_key;
        } else {
            foreach ($tiers as $k => $t) {
                if (isset($t['id']) && $t['id'] === $tier_key) {
                    $target_key = $k;
                    break;
                }
            }
        }

        if ($target_key === null) {
            $wpdb->query('ROLLBACK');
            $in_tx = false;
            return new WP_Error('invalid_tier', __('Requested ticket tier does not exist for this event.', 'eventpass-core'));
        }

        $result = $mutator($tiers[$target_key]);
        if (is_wp_error($result)) {
            $wpdb->query('ROLLBACK');
            $in_tx = false;
            return $result;
        }

        $updated = $wpdb->update(
            $wpdb->postmeta,
            ['meta_value' => maybe_serialize($tiers)],
            ['meta_id' => intval($row->meta_id)],
            ['%s'],
            ['%d']
        );

        if ($updated === false) {
            $wpdb->query('ROLLBACK');
            $in_tx = false;
            return new WP_Error('inventory_update_failed', __('Failed to persist ticket inventory update.', 'eventpass-core'));
        }

        $wpdb->query('COMMIT');
        $in_tx = false;

        // Invalidate post meta cache so subsequent reads see the committed inventory
        wp_cache_delete($event_id, 'post_meta');
        return true;
    } finally {
        if ($in_tx) {
            $wpdb->query('ROLLBACK');
        }
        $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
    }
}

/**
 * Decrement inventory atomically to prevent overselling race conditions
 *
 * @param int    $event_id           Event Post ID
 * @param string $tier_key           Tier key/index (e.g. 'general', 'vip', '0', '1', 'early-bird')
 * @param int    $quantity_requested Number of tickets to reserve
 * @return bool|WP_Error             True on success, WP_Error on failure
 */
function eventpass_reserve_tickets($event_id, $tier_key, $quantity_requested) {
    $quantity_requested = intval($quantity_requested);
    if ($quantity_requested <= 0) {
        return new WP_Error('invalid_quantity', __('Quantity requested must be greater than zero.', 'eventpass-core'));
    }

    return eventpass_mutate_event_tiers($event_id, $tier_key, function (&$tier) use ($quantity_requested) {
        $available = intval($tier['available_quantity'] ?? 0);
        if ($available < $quantity_requested) {
            return new WP_Error('sold_out', sprintf(
                __('Insufficient inventory: only %d ticket(s) remain for %s.', 'eventpass-core'),
                $available,
                esc_html($tier['name'] ?? 'this tier')
            ));
        }

        $tier['available_quantity'] = $available - $quantity_requested;
        $tier['sold_quantity']      = intval($tier['sold_quantity'] ?? 0) + $quantity_requested;
        return true;
    });
}

/**
 * Release reserved tickets back to inventory (for cancellations/timeouts)
 */
function eventpass_release_tickets($event_id, $tier_key, $quantity) {
    $quantity = intval($quantity);
    if ($quantity <= 0) {
        return false;
    }

    $res = eventpass_mutate_event_tiers($event_id, $tier_key, function (&$tier) use ($quantity) {
        $available = intval($tier['available_quantity'] ?? 0);
        $sold      = intval($tier['sold_quantity'] ?? 0);
        $total_cap = isset($tier['total_quantity']) ? intval($tier['total_quantity']) : null;

        $new_available = $available + $quantity;
        if ($total_cap !== null && $total_cap >= 0) {
            $new_available = min($total_cap, $new_available);
        }

        $tier['available_quantity'] = $new_available;
        $tier['sold_quantity']      = max(0, $sold - $quantity);
        return true;
    });

    return !is_wp_error($res);
}

/**
 * Issue a verified digital pass post in ep_ticket
 */
function eventpass_issue_digital_pass($event_id, $tier_key, $user_id, $holder_name, $holder_email) {
    if (function_exists('eventpass_is_non_ticketed_event') && eventpass_is_non_ticketed_event($event_id)) {
        return false;
    }
    $tiers = get_post_meta($event_id, '_ep_ticket_tiers', true);
    $tier = $tiers[$tier_key] ?? [];
    $tier_name = $tier['name'] ?? 'General Admission';

    // Generate cryptographic token
    $hex = strtoupper(substr(md5(uniqid(wp_rand(), true)), 0, 6));
    $prefix = strtoupper(preg_replace('/[^A-Z]/', '', substr($tier_name, 0, 3)));
    if (empty($prefix)) $prefix = 'GEN';
    $token = "EP-NAM-{$prefix}-{$hex}";

    $post_id = wp_insert_post([
        'post_title'   => "{$token} - " . get_the_title($event_id),
        'post_type'    => 'ep_ticket',
        'post_status'  => 'publish',
    ]);

    if (!is_wp_error($post_id)) {
        update_post_meta($post_id, '_ep_ticket_event_id', $event_id);
        update_post_meta($post_id, '_ep_ticket_tier', $tier_name);
        update_post_meta($post_id, '_ep_ticket_tier_key', $tier_key);
        update_post_meta($post_id, '_ep_ticket_user_id', $user_id);
        update_post_meta($post_id, '_ep_ticket_holder', $holder_name);
        update_post_meta($post_id, '_ep_ticket_email', $holder_email);
        update_post_meta($post_id, '_ep_ticket_token', $token);
        update_post_meta($post_id, '_ep_ticket_status', 'valid');
        update_post_meta($post_id, '_ep_ticket_issued_at', current_time('mysql'));
        return $token;
    }

    return false;
}
