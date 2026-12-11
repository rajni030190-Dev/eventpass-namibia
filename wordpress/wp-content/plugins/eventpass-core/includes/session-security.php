<?php
/**
 * Session Expiration & Idle Timeout Security Engine
 *
 * Enforces bounded authentication cookie lifetimes, role-based idle timeouts,
 * and absolute session ceilings so inactive accounts cannot remain logged in
 * across days/weeks.
 *
 * @package EventPass_Namibia
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Determine if a user holds a privileged role (Admin, Organiser, Gate Staff)
 */
function eventpass_is_privileged_user($user_id = 0) {
    $user = $user_id ? get_userdata($user_id) : wp_get_current_user();
    if (!$user || !$user->exists()) {
        return false;
    }
    if (user_can($user, 'manage_options')) {
        return true;
    }
    $roles = (array) $user->roles;
    return (bool) array_intersect($roles, ['event_organiser', 'ep_organiser', 'event_gate_staff']);
}

/**
 * 1. Enforce strict authentication cookie lifetimes (replaces WordPress 14-day default)
 *    - Standard session: 2 hours
 *    - Remember me: 12 hours (privileged) / 24 hours (customers)
 */
add_filter('auth_cookie_expiration', function ($length, $user_id, $remember) {
    if ($remember) {
        return eventpass_is_privileged_user($user_id)
            ? (12 * HOUR_IN_SECONDS)
            : DAY_IN_SECONDS;
    }
    return 2 * HOUR_IN_SECONDS;
}, 99, 3);

/**
 * 2. Stamp session start & last activity timestamps on login / cookie issuance
 */
function eventpass_stamp_session_activity($user_id) {
    $user_id = intval($user_id);
    if ($user_id <= 0) {
        return;
    }
    $now = time();
    update_user_meta($user_id, '_ep_session_started_at', $now);
    update_user_meta($user_id, '_ep_last_activity', $now);
}

add_action('wp_login', function ($user_login, $user) {
    if ($user && isset($user->ID)) {
        eventpass_stamp_session_activity($user->ID);
    }
}, 10, 2);

add_action('set_auth_cookie', function ($auth_cookie, $expire, $expiration, $user_id) {
    eventpass_stamp_session_activity($user_id);
}, 10, 4);

/**
 * 3. Enforce server-side idle timeout and absolute session ceiling on every request
 */
add_action('init', function () {
    if (wp_doing_cron() || !is_user_logged_in()) {
        return;
    }

    $user_id = get_current_user_id();
    if ($user_id <= 0) {
        return;
    }

    $now        = time();
    $privileged = eventpass_is_privileged_user($user_id);

    // Idle timeout: 30 minutes for Admin/Organiser/Staff, 2 hours for Customers
    $idle_limit = $privileged ? (30 * MINUTE_IN_SECONDS) : (2 * HOUR_IN_SECONDS);
    // Absolute maximum session lifetime: 12 hours for privileged, 24 hours for customers
    $max_lifetime = $privileged ? (12 * HOUR_IN_SECONDS) : DAY_IN_SECONDS;

    $last_activity = intval(get_user_meta($user_id, '_ep_last_activity', true));
    $started_at    = intval(get_user_meta($user_id, '_ep_session_started_at', true));

    $expired = false;

    // Invalidate legacy 14-day cookies issued before session security was enabled
    if (defined('LOGGED_IN_COOKIE') && !empty($_COOKIE[LOGGED_IN_COOKIE])) {
        $parts = explode('|', $_COOKIE[LOGGED_IN_COOKIE]);
        if (isset($parts[1]) && (intval($parts[1]) - $now) > DAY_IN_SECONDS) {
            $expired = true;
        }
    }

    if (!$expired && $last_activity > 0 && ($now - $last_activity) > $idle_limit) {
        $expired = true;
    }

    if (!$expired && $started_at > 0 && ($now - $started_at) > $max_lifetime) {
        $expired = true;
    }

    if ($expired) {
        delete_user_meta($user_id, '_ep_last_activity');
        delete_user_meta($user_id, '_ep_session_started_at');
        wp_logout();

        $is_rest = defined('REST_REQUEST') && REST_REQUEST;
        if (!wp_doing_ajax() && !$is_rest) {
            $login_url = add_query_arg('session_expired', '1', home_url('/customer-login/'));
            wp_safe_redirect($login_url);
            exit;
        }
        return;
    }

    // Update activity timestamp (throttled to every 60s to avoid DB churn)
    if ($started_at <= 0) {
        update_user_meta($user_id, '_ep_session_started_at', $now);
    }
    if ($last_activity <= 0 || ($now - $last_activity) >= 60) {
        update_user_meta($user_id, '_ep_last_activity', $now);
    }
}, 1);
