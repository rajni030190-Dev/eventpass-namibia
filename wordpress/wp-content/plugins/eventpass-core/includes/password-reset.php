<?php
/**
 * EventPass Namibia - Secure Password Reset & OTP Engine
 *
 * Enforces registered-email-only OTP dispatch, cryptographic OTP/token hashing
 * bound to user ID and request ID, single-use expiry, attempt caps, and rate limiting.
 *
 * @package EventPass_Core
 */

if (!defined('ABSPATH')) {
    exit;
}

class EventPass_Password_Reset {

    const OTP_TTL                  = 900;  // 15 minutes
    const RESET_TOKEN_TTL          = 600;  // 10 minutes
    const MAX_OTP_ATTEMPTS         = 5;    // Max wrong OTP tries per request
    const REQUEST_COOLDOWN_SECONDS = 60;   // Min seconds between OTP requests
    const MAX_REQUESTS_PER_WINDOW  = 3;    // Max OTP requests per rate window
    const RATE_WINDOW_SECONDS      = 900;  // 15-minute rate-limit window

    const META_OTP_HASH     = '_ep_pwd_reset_otp';
    const META_OTP_EXP      = '_ep_pwd_reset_otp_exp';
    const META_OTP_ATTEMPTS = '_ep_pwd_reset_otp_attempts';
    const META_REQUEST_ID   = '_ep_pwd_reset_request_id';
    const META_TOKEN_HASH   = '_ep_pwd_reset_token';
    const META_TOKEN_EXP    = '_ep_pwd_reset_token_exp';

    /**
     * Generic response message that never reveals account existence.
     */
    public static function generic_dispatch_message() {
        return 'If an account is registered with that email address, a 6-digit verification code has been sent to it.';
    }

    /**
     * Resolve client IP address safely for rate limiting.
     */
    public static function get_client_ip() {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        return sanitize_text_field((string) $ip);
    }

    /**
     * Hash OTP bound to user ID, request ID, and WordPress auth salt.
     */
    public static function hash_otp($otp, $user_id, $request_id) {
        $payload = trim((string) $otp) . '|' . (int) $user_id . '|' . (string) $request_id;
        return hash_hmac('sha256', $payload, wp_salt('auth'));
    }

    /**
     * Hash single-use reset token bound to user ID and request ID.
     */
    public static function hash_reset_token($token, $user_id, $request_id) {
        $payload = (string) $token . '|' . (int) $user_id . '|' . (string) $request_id;
        return hash_hmac('sha256', $payload, wp_salt('secure_auth'));
    }

    /**
     * Clear OTP-specific user meta.
     */
    public static function clear_otp_meta($user_id) {
        delete_user_meta($user_id, self::META_OTP_HASH);
        delete_user_meta($user_id, self::META_OTP_EXP);
        delete_user_meta($user_id, self::META_OTP_ATTEMPTS);
    }

    /**
     * Clear all password reset meta (OTP + reset token + request ID).
     */
    public static function clear_all_reset_meta($user_id) {
        self::clear_otp_meta($user_id);
        delete_user_meta($user_id, self::META_REQUEST_ID);
        delete_user_meta($user_id, self::META_TOKEN_HASH);
        delete_user_meta($user_id, self::META_TOKEN_EXP);
    }

    /**
     * Check and update rate limits for OTP requests (by email and client IP).
     */
    private static function check_and_increment_rate_limit($normalized_email, $client_ip) {
        $email_hash = hash('sha256', $normalized_email);
        $ip_hash    = hash('sha256', $client_ip ?: '0.0.0.0');

        $cd_key = 'ep_pwd_cd_' . substr($email_hash, 0, 24);
        if (get_transient($cd_key)) {
            return [
                'allowed' => false,
                'message' => 'Please wait 60 seconds before requesting another verification code.',
            ];
        }

        $em_win_key = 'ep_pwd_rl_em_' . substr($email_hash, 0, 24);
        $em_count   = (int) get_transient($em_win_key);
        if ($em_count >= self::MAX_REQUESTS_PER_WINDOW) {
            return [
                'allowed' => false,
                'message' => 'Too many password reset requests. Please try again in 15 minutes.',
            ];
        }

        $ip_win_key = 'ep_pwd_rl_ip_' . substr($ip_hash, 0, 24);
        $ip_count   = (int) get_transient($ip_win_key);
        if ($ip_count >= (self::MAX_REQUESTS_PER_WINDOW * 3)) {
            return [
                'allowed' => false,
                'message' => 'Too many password reset requests from your network. Please try again later.',
            ];
        }

        set_transient($cd_key, 1, self::REQUEST_COOLDOWN_SECONDS);
        set_transient($em_win_key, $em_count + 1, self::RATE_WINDOW_SECONDS);
        set_transient($ip_win_key, $ip_count + 1, self::RATE_WINDOW_SECONDS);

        return ['allowed' => true, 'message' => ''];
    }

    /**
     * Step 1: Request a password reset OTP.
     * Only registered accounts receive an OTP, and only at their registered user_email.
     */
    public static function request_otp($raw_email, $client_ip = '') {
        $email = sanitize_email(trim((string) $raw_email));
        if (empty($email) || !is_email($email)) {
            return [
                'success'      => false,
                'rate_limited' => false,
                'dispatched'   => false,
                'message'      => 'Please enter a valid email address.',
            ];
        }

        $normalized_email = strtolower($email);
        $ip = $client_ip !== '' ? $client_ip : self::get_client_ip();

        $rl = self::check_and_increment_rate_limit($normalized_email, $ip);
        if (!$rl['allowed']) {
            return [
                'success'      => false,
                'rate_limited' => true,
                'dispatched'   => false,
                'message'      => $rl['message'],
            ];
        }

        $user = get_user_by('email', $email);
        $is_valid_owner = (
            $user instanceof WP_User &&
            $user->exists() &&
            !empty($user->user_email) &&
            is_email($user->user_email) &&
            strcasecmp(trim($user->user_email), $email) === 0
        );

        if (!$is_valid_owner) {
            // Do NOT create OTP or send any email; return identical generic response.
            return [
                'success'      => true,
                'rate_limited' => false,
                'dispatched'   => false,
                'request_id'   => bin2hex(random_bytes(16)),
                'email'        => $email,
                'message'      => self::generic_dispatch_message(),
            ];
        }

        // Invalidate any previous OTPs and any previously issued reset session tokens
        self::clear_all_reset_meta($user->ID);

        $otp        = sprintf('%06d', random_int(100000, 999999));
        $request_id = bin2hex(random_bytes(16));
        $otp_hash   = self::hash_otp($otp, $user->ID, $request_id);

        update_user_meta($user->ID, self::META_OTP_HASH, $otp_hash);
        update_user_meta($user->ID, self::META_OTP_EXP, time() + self::OTP_TTL);
        update_user_meta($user->ID, self::META_OTP_ATTEMPTS, 0);
        update_user_meta($user->ID, self::META_REQUEST_ID, $request_id);

        $dispatched = false;
        if (class_exists('EventPass_Notification_Engine')) {
            $dispatched = (bool) EventPass_Notification_Engine::notify_password_reset_otp($user->ID, $otp);
        }

        return [
            'success'      => true,
            'rate_limited' => false,
            'dispatched'   => $dispatched,
            'request_id'   => $request_id,
            'email'        => $user->user_email,
            'message'      => self::generic_dispatch_message(),
        ];
    }

    /**
     * Step 2: Verify the 6-digit OTP bound to the registered email and request ID.
     */
    public static function verify_otp($raw_email, $raw_otp, $request_id) {
        $email       = sanitize_email(trim((string) $raw_email));
        $entered_otp = preg_replace('/\D/', '', (string) $raw_otp);
        $request_id  = sanitize_text_field((string) $request_id);

        if (empty($email) || !is_email($email) || strlen($entered_otp) !== 6 || empty($request_id)) {
            return [
                'success' => false,
                'restart' => false,
                'message' => 'Invalid or expired verification code. Please check your email and try again.',
            ];
        }

        $user = get_user_by('email', $email);
        if (!$user || !$user->exists()) {
            return [
                'success' => false,
                'restart' => false,
                'message' => 'Invalid or expired verification code. Please check your email and try again.',
            ];
        }

        $attempts          = (int) get_user_meta($user->ID, self::META_OTP_ATTEMPTS, true);
        $exp               = (int) get_user_meta($user->ID, self::META_OTP_EXP, true);
        $stored_hash       = (string) get_user_meta($user->ID, self::META_OTP_HASH, true);
        $stored_request_id = (string) get_user_meta($user->ID, self::META_REQUEST_ID, true);

        if ($attempts >= self::MAX_OTP_ATTEMPTS) {
            self::clear_all_reset_meta($user->ID);
            return [
                'success' => false,
                'restart' => true,
                'message' => 'Too many failed verification attempts. Please request a new code.',
            ];
        }

        if ($stored_hash === '' || $stored_request_id === '' || time() > $exp) {
            self::clear_otp_meta($user->ID);
            return [
                'success' => false,
                'restart' => true,
                'message' => 'Your verification code has expired or is invalid. Please request a new one.',
            ];
        }

        $request_matches = hash_equals($stored_request_id, $request_id);
        $expected_hash   = self::hash_otp($entered_otp, $user->ID, $stored_request_id);
        $otp_matches     = $request_matches && hash_equals($stored_hash, $expected_hash);

        if (!$otp_matches) {
            $new_attempts = $attempts + 1;
            update_user_meta($user->ID, self::META_OTP_ATTEMPTS, $new_attempts);
            if ($new_attempts >= self::MAX_OTP_ATTEMPTS) {
                self::clear_all_reset_meta($user->ID);
                return [
                    'success' => false,
                    'restart' => true,
                    'message' => 'Too many failed verification attempts. Please request a new code.',
                ];
            }
            $remaining = self::MAX_OTP_ATTEMPTS - $new_attempts;
            return [
                'success' => false,
                'restart' => false,
                'message' => "Invalid 6-digit verification code. Please check your email and try again ({$remaining} attempts remaining).",
            ];
        }

        // Single-use OTP verified: immediately invalidate OTP so it can never be reused
        self::clear_otp_meta($user->ID);

        $session_token = bin2hex(random_bytes(32));
        $token_hash    = self::hash_reset_token($session_token, $user->ID, $stored_request_id);

        update_user_meta($user->ID, self::META_TOKEN_HASH, $token_hash);
        update_user_meta($user->ID, self::META_TOKEN_EXP, time() + self::RESET_TOKEN_TTL);

        return [
            'success'     => true,
            'restart'     => false,
            'reset_token' => $session_token,
            'request_id'  => $stored_request_id,
            'email'       => $user->user_email,
            'message'     => '✓ Code verified! Please set your new secure password.',
        ];
    }

    /**
     * Step 3: Complete password reset using verified single-use reset token.
     */
    public static function complete_reset($raw_email, $token, $request_id, $pass1, $pass2) {
        $email      = sanitize_email(trim((string) $raw_email));
        $token      = sanitize_text_field((string) $token);
        $request_id = sanitize_text_field((string) $request_id);
        $pass1      = (string) $pass1;
        $pass2      = (string) $pass2;

        if (empty($email) || !is_email($email) || empty($token) || empty($request_id)) {
            return [
                'success' => false,
                'restart' => true,
                'message' => 'Password reset session has expired or is invalid. Please restart.',
            ];
        }

        $user = get_user_by('email', $email);
        if (!$user || !$user->exists()) {
            return [
                'success' => false,
                'restart' => true,
                'message' => 'Password reset session has expired or is invalid. Please restart.',
            ];
        }

        $stored_token_hash = (string) get_user_meta($user->ID, self::META_TOKEN_HASH, true);
        $token_exp         = (int) get_user_meta($user->ID, self::META_TOKEN_EXP, true);
        $stored_request_id = (string) get_user_meta($user->ID, self::META_REQUEST_ID, true);

        $valid_session = (
            $stored_token_hash !== '' &&
            $stored_request_id !== '' &&
            time() <= $token_exp &&
            hash_equals($stored_request_id, $request_id) &&
            hash_equals($stored_token_hash, self::hash_reset_token($token, $user->ID, $stored_request_id))
        );

        if (!$valid_session) {
            self::clear_all_reset_meta($user->ID);
            return [
                'success' => false,
                'restart' => true,
                'message' => 'Password reset session has expired or is invalid. Please restart.',
            ];
        }

        if ($pass1 === '' || $pass2 === '') {
            return [
                'success' => false,
                'restart' => false,
                'message' => 'Please fill in both password fields.',
            ];
        }

        if ($pass1 !== $pass2) {
            return [
                'success' => false,
                'restart' => false,
                'message' => 'Passwords do not match. Please re-enter.',
            ];
        }

        if (strlen($pass1) < 8) {
            return [
                'success' => false,
                'restart' => false,
                'message' => 'Password must be at least 8 characters long.',
            ];
        }

        // Update password for the verified account only & invalidate all active sessions + reset meta
        wp_set_password($pass1, $user->ID);
        if (class_exists('WP_Session_Tokens')) {
            WP_Session_Tokens::get_instance($user->ID)->destroy_all();
        }
        self::clear_all_reset_meta($user->ID);

        return [
            'success' => true,
            'restart' => false,
            'message' => 'Password updated successfully! You can now sign in with your new password.',
        ];
    }
}
