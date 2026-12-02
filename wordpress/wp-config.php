<?php
/**
 * EventPass Namibia - WordPress Configuration
 * Standardized WordPress Core Architecture (Environment-Driven Secrets)
 */

// Load environment variables from .env (project root or web root) if present
(function () {
    $env_paths = [
        dirname(__DIR__) . '/.env',
        __DIR__ . '/.env',
    ];
    foreach ($env_paths as $env_file) {
        if (!is_file($env_file) || !is_readable($env_file)) {
            continue;
        }
        $lines = file($env_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            continue;
        }
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || $trimmed[0] === '#' || strpos($trimmed, '=') === false) {
                continue;
            }
            list($key, $val) = explode('=', $trimmed, 2);
            $key = trim($key);
            $val = trim($val);
            if (strlen($val) >= 2 && (($val[0] === '"' && substr($val, -1) === '"') || ($val[0] === "'" && substr($val, -1) === "'"))) {
                $val = substr($val, 1, -1);
            }
            if ($key !== '' && getenv($key) === false) {
                putenv("{$key}={$val}");
                $_ENV[$key] = $val;
            }
        }
        break;
    }
})();

// Helper for reading environment variables with optional non-secret default
if (!function_exists('ep_env')) {
    function ep_env($key, $default = '') {
        $val = getenv($key);
        return ($val !== false && $val !== '') ? $val : $default;
    }
}

// ** Database settings - EventPass Namibia (configured via environment variables) ** //
define( 'DB_NAME', ep_env('DB_NAME') );
define( 'DB_USER', ep_env('DB_USER') );
define( 'DB_PASSWORD', ep_env('DB_PASSWORD') );
define( 'DB_HOST', ep_env('DB_HOST', '127.0.0.1:3306') );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

// ** Authentication unique keys and salts (configured via environment variables) ** //
define( 'AUTH_KEY',         ep_env('AUTH_KEY') );
define( 'SECURE_AUTH_KEY',  ep_env('SECURE_AUTH_KEY') );
define( 'LOGGED_IN_KEY',    ep_env('LOGGED_IN_KEY') );
define( 'NONCE_KEY',        ep_env('NONCE_KEY') );
define( 'AUTH_SALT',        ep_env('AUTH_SALT') );
define( 'SECURE_AUTH_SALT', ep_env('SECURE_AUTH_SALT') );
define( 'LOGGED_IN_SALT',   ep_env('LOGGED_IN_SALT') );
define( 'NONCE_SALT',       ep_env('NONCE_SALT') );

// ** Fail closed if critical secrets/salts are missing ** //
foreach ( ['DB_NAME', 'DB_USER', 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'] as $ep_req_const ) {
    if ( ! defined( $ep_req_const ) || constant( $ep_req_const ) === '' ) {
        http_response_code( 500 );
        exit( 'Configuration error: missing required environment secret (' . $ep_req_const . ').' );
    }
}

// ** Database Table prefix ** //
$table_prefix = 'wp_';

// ** Site URLs ** //
define( 'WP_HOME', ep_env('WP_HOME', 'http://localhost:8080') );
define( 'WP_SITEURL', ep_env('WP_SITEURL', 'http://localhost:8080') );

// ** File System Method ** //
define( 'FS_METHOD', 'direct' );

// ** Debugging Mode (off by default; enable explicitly via .env in local dev only) ** //
define( 'WP_DEBUG', filter_var(ep_env('WP_DEBUG', 'false'), FILTER_VALIDATE_BOOLEAN) );
define( 'WP_DEBUG_LOG', filter_var(ep_env('WP_DEBUG_LOG', 'false'), FILTER_VALIDATE_BOOLEAN) );
define( 'WP_DEBUG_DISPLAY', false );
@ini_set( 'display_errors', 0 );

// ** Disable Automatic Updates ** //
define( 'AUTOMATIC_UPDATER_DISABLED', true );
define( 'WP_AUTO_UPDATE_CORE', false );

// =============================================================================
// EVENTPASS NAMIBIA - BREVO PRODUCTION SMTP CONFIGURATION (SOW MODULE 3 & 4)
// Configure via environment variables (BREVO_SMTP_USER, BREVO_SMTP_KEY, etc.).
// =============================================================================
define( 'BREVO_SMTP_HOST', ep_env('BREVO_SMTP_HOST', 'smtp-relay.brevo.com') );
define( 'BREVO_SMTP_PORT', intval(ep_env('BREVO_SMTP_PORT', '587')) );
define( 'BREVO_SMTP_SECURE', ep_env('BREVO_SMTP_SECURE', 'tls') );
define( 'BREVO_SMTP_USER', ep_env('BREVO_SMTP_USER') );
define( 'BREVO_SMTP_KEY', ep_env('BREVO_SMTP_KEY') );
define( 'BREVO_SENDER_EMAIL', ep_env('BREVO_SENDER_EMAIL', 'no-reply@eventpass.com.na') );
define( 'BREVO_SENDER_NAME', ep_env('BREVO_SENDER_NAME', 'EventPass Namibia') );

// =============================================================================
// FINATIC NAMIBIA PAYMENT GATEWAY CONFIGURATION (SOW MODULE 5)
// Configure via environment variables (FINATIC_LIVE_MODE, FINATIC_MERCHANT_ID,
// FINATIC_API_KEY, FINATIC_SECRET_KEY) or Admin Hub settings.
// =============================================================================
define( 'FINATIC_LIVE_MODE', filter_var(ep_env('FINATIC_LIVE_MODE', 'false'), FILTER_VALIDATE_BOOLEAN) );
if ( ep_env('FINATIC_MERCHANT_ID') !== '' ) {
    define( 'FINATIC_MERCHANT_ID', ep_env('FINATIC_MERCHANT_ID') );
}
if ( ep_env('FINATIC_API_KEY') !== '' ) {
    define( 'FINATIC_API_KEY', ep_env('FINATIC_API_KEY') );
}
if ( ep_env('FINATIC_SECRET_KEY') !== '' ) {
    define( 'FINATIC_SECRET_KEY', ep_env('FINATIC_SECRET_KEY') );
}

/** Absolute path to the WordPress directory. */
if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', __DIR__ . '/' );
}

/** Sets up WordPress vars and included files. */
require_once ABSPATH . 'wp-settings.php';
