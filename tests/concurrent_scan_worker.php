<?php
/**
 * Isolated Concurrent Scan Worker (invoked in parallel by test_scanner_security_and_concurrency.php)
 */
define('DOING_CRON', false);
require_once __DIR__ . '/../wordpress/wp-load.php';

$user_id  = intval($argv[1] ?? 0);
$event_id = intval($argv[2] ?? 0);
$token    = trim($argv[3] ?? '');

wp_set_current_user($user_id);
$res = eventpass_validate_ticket_scan($token, $event_id);
echo wp_json_encode($res);
