<?php
/**
 * Security Test Suite: Forgot Password & OTP Workflow
 *
 * Tests all 10 security requirements against WordPress + EventPass_Password_Reset.
 * Creates isolated test users, intercepts wp_mail() without external SMTP, and cleans up.
 */

require_once __DIR__ . '/../wordpress/wp-load.php';

$passed = 0;
$failed = 0;

function ep_assert($condition, $name, $detail = '') {
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "[PASS] {$name}" . ($detail !== '' ? " - {$detail}" : '') . "\n";
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " - {$detail}" : '') . "\n";
    }
}

function ep_clear_rl_transients($email, $ip = '127.0.0.1') {
    $em_hash = hash('sha256', strtolower($email));
    $ip_hash = hash('sha256', $ip);
    delete_transient('ep_pwd_cd_' . substr($em_hash, 0, 24));
    delete_transient('ep_pwd_rl_em_' . substr($em_hash, 0, 24));
    delete_transient('ep_pwd_rl_ip_' . substr($ip_hash, 0, 24));
}

// Intercept wp_mail to capture recipient, subject, and body without sending real external mail
$captured_mails = [];
add_filter('pre_wp_mail', function ($null, $atts) use (&$captured_mails) {
    $captured_mails[] = $atts;
    return true;
}, 10, 2);

$ts = time();
$emailA = "ep_sec_test_a_{$ts}@example.com";
$emailB = "ep_sec_test_b_{$ts}@example.com";
$unregEmail = "ep_sec_unreg_{$ts}@example.com";

$uidA = wp_insert_user([
    'user_login' => "ep_sec_a_{$ts}",
    'user_email' => $emailA,
    'user_pass'  => 'OldPassA@2026',
    'role'       => 'event_customer',
]);
$uidB = wp_insert_user([
    'user_login' => "ep_sec_b_{$ts}",
    'user_email' => $emailB,
    'user_pass'  => 'OldPassB@2026',
    'role'       => 'event_customer',
]);

if (is_wp_error($uidA) || is_wp_error($uidB)) {
    echo "[FATAL] Could not create test users.\n";
    exit(1);
}

ep_clear_rl_transients($emailA);
ep_clear_rl_transients($emailB);
ep_clear_rl_transients($unregEmail);

try {
    // 1. Unregistered email: no OTP, no email, identical generic message
    $captured_mails = [];
    $resUnreg = EventPass_Password_Reset::request_otp($unregEmail, '127.0.0.1');
    ep_assert(
        $resUnreg['success'] === true && $resUnreg['dispatched'] === false && count($captured_mails) === 0,
        'PR01 - Unregistered email sends no OTP and no email'
    );

    // 2. Registered email: OTP sent exclusively to registered email, stored as HMAC hash
    $captured_mails = [];
    ep_clear_rl_transients($emailA);
    $resReg = EventPass_Password_Reset::request_otp($emailA, '127.0.0.1');
    $otp1 = '';
    if (!empty($captured_mails[0]['subject']) && preg_match('/(\d{6})/', $captured_mails[0]['subject'], $m)) {
        $otp1 = $m[1];
    }
    $storedHash1 = get_user_meta($uidA, EventPass_Password_Reset::META_OTP_HASH, true);
    ep_assert(
        $resReg['success'] === true &&
        $resReg['dispatched'] === true &&
        count($captured_mails) === 1 &&
        $captured_mails[0]['to'] === $emailA &&
        strlen($otp1) === 6 &&
        $storedHash1 !== $otp1 &&
        strlen($storedHash1) === 64,
        'PR02 - Registered email receives 6-digit OTP exclusively; stored as SHA-256 HMAC hash'
    );

    // 2b. Identical message for registered vs unregistered email (no enumeration)
    ep_assert(
        $resUnreg['message'] === $resReg['message'],
        'PR03 - Generic message is identical for registered and unregistered emails'
    );

    // 3. Incorrect OTP rejected & attempt counter incremented
    $wrongOtp = ($otp1 === '000000') ? '999999' : '000000';
    $resWrong = EventPass_Password_Reset::verify_otp($emailA, $wrongOtp, $resReg['request_id']);
    $attemptsAfterWrong = (int) get_user_meta($uidA, EventPass_Password_Reset::META_OTP_ATTEMPTS, true);
    ep_assert(
        $resWrong['success'] === false && $attemptsAfterWrong === 1,
        'PR04 - Incorrect OTP rejected and attempt count incremented'
    );

    // 4. Cross-account & wrong request_id rejected
    $resCrossAcct = EventPass_Password_Reset::verify_otp($emailB, $otp1, $resReg['request_id']);
    $resWrongReq  = EventPass_Password_Reset::verify_otp($emailA, $otp1, 'deadbeefdeadbeefdeadbeefdeadbeef');
    ep_assert(
        $resCrossAcct['success'] === false && $resWrongReq['success'] === false,
        'PR05 - OTP bound to specific user account and request_id'
    );

    // 5. Expired OTP rejected & cleared
    update_user_meta($uidA, EventPass_Password_Reset::META_OTP_EXP, time() - 30);
    $resExp = EventPass_Password_Reset::verify_otp($emailA, $otp1, $resReg['request_id']);
    ep_assert(
        $resExp['success'] === false &&
        $resExp['restart'] === true &&
        get_user_meta($uidA, EventPass_Password_Reset::META_OTP_HASH, true) === '',
        'PR06 - Expired OTP is rejected and cleared'
    );

    // 6. Rate limiting: cooldown & max requests per window
    $captured_mails = [];
    $resCooldown = EventPass_Password_Reset::request_otp($emailA, '127.0.0.1');
    ep_assert(
        $resCooldown['success'] === false && $resCooldown['rate_limited'] === true && count($captured_mails) === 0,
        'PR07 - Cooldown blocks immediate repeated OTP request'
    );

    // Bypass cooldown only (keep window count) to test window cap of 3
    $emHashA = hash('sha256', strtolower($emailA));
    delete_transient('ep_pwd_cd_' . substr($emHashA, 0, 24));
    $resReq2 = EventPass_Password_Reset::request_otp($emailA, '127.0.0.1'); // #2
    delete_transient('ep_pwd_cd_' . substr($emHashA, 0, 24));
    $resReq3 = EventPass_Password_Reset::request_otp($emailA, '127.0.0.1'); // #3
    delete_transient('ep_pwd_cd_' . substr($emHashA, 0, 24));
    $resReq4 = EventPass_Password_Reset::request_otp($emailA, '127.0.0.1'); // #4 -> blocked
    ep_assert(
        $resReq2['dispatched'] === true && $resReq3['dispatched'] === true &&
        $resReq4['success'] === false && $resReq4['rate_limited'] === true,
        'PR08 - Rate limiter blocks 4th OTP request in 15-minute window'
    );

    // Extract latest OTP from $captured_mails (index 1 corresponds to $resReq3)
    $otp3 = '';
    $lastMail = end($captured_mails);
    if (!empty($lastMail['subject']) && preg_match('/(\d{6})/', $lastMail['subject'], $m)) {
        $otp3 = $m[1];
    }

    // 7. Old OTP invalidated when new request is generated
    $resOldOtp = EventPass_Password_Reset::verify_otp($emailA, $otp1, $resReg['request_id']);
    ep_assert(
        $resOldOtp['success'] === false,
        'PR09 - Previous OTP invalidated when new reset request is generated'
    );

    // 8. Valid OTP succeeds once and cannot be reused
    $resVerifyOk = EventPass_Password_Reset::verify_otp($emailA, $otp3, $resReq3['request_id']);
    $resReuseOtp = EventPass_Password_Reset::verify_otp($emailA, $otp3, $resReq3['request_id']);
    ep_assert(
        $resVerifyOk['success'] === true &&
        !empty($resVerifyOk['reset_token']) &&
        $resReuseOtp['success'] === false,
        'PR10 - Valid OTP succeeds once and reuse is rejected'
    );

    // 9. Brute-force lockout after 5 wrong OTP attempts (User B)
    $captured_mails = [];
    ep_clear_rl_transients($emailB);
    $resB = EventPass_Password_Reset::request_otp($emailB, '127.0.0.1');
    $otpB = '';
    if (!empty($captured_mails[0]['subject']) && preg_match('/(\d{6})/', $captured_mails[0]['subject'], $m)) {
        $otpB = $m[1];
    }
    $wrongOtpB = ($otpB === '111111') ? '222222' : '111111';
    for ($i = 0; $i < 5; $i++) {
        $bfRes = EventPass_Password_Reset::verify_otp($emailB, $wrongOtpB, $resB['request_id']);
    }
    $resBAfterLock = EventPass_Password_Reset::verify_otp($emailB, $otpB, $resB['request_id']);
    ep_assert(
        $bfRes['restart'] === true && $resBAfterLock['success'] === false,
        'PR11 - Brute-force lockout invalidates OTP after 5 failed attempts'
    );

    // 10. Password reset bound to User A only, token single-use, User B untouched
    $resCrossReset = EventPass_Password_Reset::complete_reset($emailB, $resVerifyOk['reset_token'], $resReq3['request_id'], 'NewPassA@2026', 'NewPassA@2026');
    ep_assert(
        $resCrossReset['success'] === false,
        'PR12 - Cross-account password reset with User A token rejected'
    );

    $resShortPass = EventPass_Password_Reset::complete_reset($emailA, $resVerifyOk['reset_token'], $resReq3['request_id'], 'short', 'short');
    $resResetOk   = EventPass_Password_Reset::complete_reset($emailA, $resVerifyOk['reset_token'], $resReq3['request_id'], 'NewPassA@2026', 'NewPassA@2026');
    $resReuseTok  = EventPass_Password_Reset::complete_reset($emailA, $resVerifyOk['reset_token'], $resReq3['request_id'], 'Another@2026', 'Another@2026');

    $userAAfter = get_user_by('id', $uidA);
    $userBAfter = get_user_by('id', $uidB);

    ep_assert(
        $resShortPass['success'] === false &&
        $resResetOk['success'] === true &&
        $resReuseTok['success'] === false &&
        wp_check_password('NewPassA@2026', $userAAfter->user_pass, $uidA) &&
        wp_check_password('OldPassB@2026', $userBAfter->user_pass, $uidB),
        'PR13 - Password reset updates associated account only and invalidates reset token'
    );
} finally {
    // Clean up test users and transients
    require_once ABSPATH . 'wp-admin/includes/user.php';
    wp_delete_user($uidA);
    wp_delete_user($uidB);
    ep_clear_rl_transients($emailA);
    ep_clear_rl_transients($emailB);
    ep_clear_rl_transients($unregEmail);
}

echo "\nSUMMARY: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
