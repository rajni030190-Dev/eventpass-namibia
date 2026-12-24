<?php
/**
 * Template Name: Customer Dashboard
 *
 * @package EventPass_Namibia
 */

if ( ! is_user_logged_in() ) {
    wp_redirect( home_url('/login') );
    exit;
}

$current_user = wp_get_current_user();
$user_id      = $current_user->ID;
$full_name    = !empty($current_user->display_name) ? $current_user->display_name : $current_user->user_login;
$user_email   = $current_user->user_email;
$phone_number = get_user_meta( $user_id, 'phone_number', true );
if ( empty($phone_number) ) $phone_number = '+264 (Unspecified)';

// Handle resend verification email action (SOW 4.2: only genuine email owners receive link)
if ( isset($_GET['ep_resend_verify']) && check_admin_referer('ep_resend_action', 'ep_rnonce') ) {
    $tok = get_user_meta( $user_id, '_ep_email_verify_token', true );
    if ( empty($tok) ) {
        $tok = wp_generate_password( 32, false );
        update_user_meta( $user_id, '_ep_email_verify_token', $tok );
    }
    if ( class_exists('EventPass_Notification_Engine') ) {
        EventPass_Notification_Engine::notify_email_verification( $user_id, $tok );
    }
    wp_redirect( home_url('/customer-dashboard/?verify_resent=1') );
    exit;
}

$is_email_verified = get_user_meta( $user_id, '_ep_email_verified', true ) === '1';

// Handle Customer EFT Transaction Reference Submission
$eft_msg = '';
$eft_err = '';
if ( $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ep_submit_eft_proof']) ) {
    if ( ! isset($_POST['ep_eft_proof_nonce']) || ! wp_verify_nonce($_POST['ep_eft_proof_nonce'], 'ep_submit_eft_proof_action') ) {
        $eft_err = 'Security session expired. Please refresh and try again.';
    } else {
        $target_oid = intval($_POST['eft_order_id'] ?? 0);
        $eft_ref    = sanitize_text_field(trim($_POST['eft_transaction_ref'] ?? ''));
        $eft_note   = sanitize_text_field(trim($_POST['eft_payment_note'] ?? ''));

        $ord_post   = get_post($target_oid);
        $ord_uid    = intval(get_post_meta($target_oid, '_ep_order_user_id', true));
        $ord_email  = get_post_meta($target_oid, '_ep_order_customer_email', true);
        $ord_status = get_post_meta($target_oid, '_ep_order_payment_status', true) ?: 'pending';

        $is_owner = ($ord_uid > 0 && $ord_uid === intval($user_id))
                 || (!empty($ord_email) && strcasecmp($ord_email, $user_email) === 0);

        if ( ! $ord_post || $ord_post->post_type !== 'ep_order' || ! $is_owner ) {
            $eft_err = 'Order not found or not authorized.';
        } elseif ( $ord_status !== OrderStatus::PENDING ) {
            $eft_err = 'This booking is no longer awaiting EFT payment.';
        } else {
            $ref_chk = function_exists('eventpass_validate_eft_reference')
                ? eventpass_validate_eft_reference($eft_ref, $target_oid)
                : ['valid' => (bool) preg_match('/^[A-Z0-9]{4,30}$/', strtoupper($eft_ref)), 'normalized' => strtoupper($eft_ref), 'error' => 'Invalid EFT reference.'];
            if ( empty($ref_chk['valid']) ) {
                $eft_err = $ref_chk['error'];
            } else {
                $clean_eft_ref = $ref_chk['normalized'];
                update_post_meta($target_oid, '_ep_eft_customer_ref', $clean_eft_ref);
                update_post_meta($target_oid, '_ep_eft_customer_note', $eft_note);
                update_post_meta($target_oid, '_ep_eft_submitted_at', current_time('mysql'));
                update_post_meta($target_oid, '_ep_eft_status', EftStatus::PROOF_SUBMITTED);
                if (class_exists('EventPass_Notification_Engine')) {
                    try {
                        EventPass_Notification_Engine::notify_admin_eft_proof_submitted($target_oid);
                    } catch (\Throwable $e) {
                        // Email failure must never interrupt EFT reference submission
                    }
                }
                $ord_num_disp = get_post_meta($target_oid, '_ep_order_number', true) ?: ('EP-' . $target_oid);
                $eft_msg = "EFT reference \"{$clean_eft_ref}\" submitted for booking {$ord_num_disp}. Admin will verify and issue your QR passes shortly.";
            }
        }
    }
}

// Handle Customer Account Details Update (SOW 4.2)
$profile_msg = '';
$profile_err = '';
if ( $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ep_cust_profile_action']) ) {
    if ( ! isset($_POST['ep_cust_profile_nonce']) || ! wp_verify_nonce($_POST['ep_cust_profile_nonce'], 'ep_cust_profile_action') ) {
        $profile_err = 'Security session expired. Please refresh and try again.';
    } else {
        $new_name  = sanitize_text_field( trim($_POST['profile_full_name'] ?? '') );
        $new_phone = sanitize_text_field( trim($_POST['profile_phone'] ?? '') );
        $new_pass  = $_POST['profile_new_password'] ?? '';

        // Namibian (+264) phone validation & normalization
        $phone_chk = function_exists('eventpass_normalize_namibia_phone')
            ? eventpass_normalize_namibia_phone($new_phone)
            : ['valid' => true, 'normalized' => $new_phone, 'error' => ''];

        if ( empty($new_name) ) {
            $profile_err = 'Full Name cannot be empty.';
        } elseif ( ! empty($new_phone) && empty($phone_chk['valid']) ) {
            $profile_err = $phone_chk['error'];
        } elseif ( ! empty($new_pass) && strlen($new_pass) < 8 ) {
            $profile_err = 'New password must be at least 8 characters long.';
        } else {
            $new_phone = ! empty($new_phone) ? $phone_chk['normalized'] : '';
            $parts = explode(' ', $new_name, 2);
            $upd = [
                'ID'           => $user_id,
                'display_name' => $new_name,
                'first_name'   => $parts[0] ?? '',
                'last_name'    => $parts[1] ?? '',
            ];
            if ( ! empty($new_pass) ) {
                $upd['user_pass'] = $new_pass;
            }
            $res = wp_update_user($upd);
            if ( is_wp_error($res) ) {
                $profile_err = $res->get_error_message();
            } else {
                update_user_meta( $user_id, 'phone_number', $new_phone );
                $full_name    = $new_name;
                $phone_number = ! empty($new_phone) ? $new_phone : '+264 (Unspecified)';
                $profile_msg  = 'Your account details have been updated successfully.';
            }
        }
    }
}

// Calculate user avatar initials
$words = explode( ' ', trim( $full_name ) );
$initials = '';
foreach ( $words as $w ) {
    if ( ! empty($w) ) {
        $initials .= strtoupper( mb_substr( $w, 0, 1 ) );
    }
    if ( strlen($initials) >= 2 ) break;
}
if ( empty($initials) ) $initials = 'EP';

// Query user passes
$user_tickets = get_posts( array(
    'post_type'      => 'ep_ticket',
    'post_status'    => 'publish',
    'posts_per_page' => 50,
    'meta_query'     => array(
        'relation' => 'OR',
        array(
            'key'     => '_ep_ticket_user_id',
            'value'   => $user_id,
            'compare' => '=',
        ),
        array(
            'key'     => '_ep_ticket_email',
            'value'   => $user_email,
            'compare' => '=',
        ),
    ),
) );

// Query real user order receipts
$user_orders = get_posts( array(
    'post_type'      => 'ep_order',
    'post_status'    => array('publish', 'pending', 'draft'),
    'posts_per_page' => 50,
    'orderby'        => 'date',
    'order'          => 'DESC',
    'meta_query'     => array(
        'relation' => 'OR',
        array(
            'key'     => '_ep_order_user_id',
            'value'   => $user_id,
            'compare' => '=',
        ),
        array(
            'key'     => '_ep_order_customer_email',
            'value'   => $user_email,
            'compare' => '=',
        ),
    ),
) );

get_header();
?>

<style>
@media print {
    body * {
        visibility: hidden !important;
    }
    #printPassContainer, #printPassContainer * {
        visibility: visible !important;
    }
    #printPassContainer {
        position: fixed !important;
        left: 0 !important;
        top: 0 !important;
        width: 100% !important;
        margin: 0 !important;
        padding: 20px !important;
        background: #ffffff !important;
        color: #0B1B3D !important;
        display: block !important;
        box-shadow: none !important;
        border: none !important;
    }
    .no-print, header, footer, .ep-page-banner, .ep-dashboard-sidebar {
        display: none !important;
    }
}
</style>

<!-- Banner Section -->
<div class="ep-page-banner no-print" style="background: linear-gradient(135deg, var(--ep-navy-deep) 0%, var(--ep-navy) 100%); color: #ffffff; padding: 3.5rem 0 2.5rem;">
    <div class="container">
        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
            <div>
                <h1 style="font-size: 2.25rem; font-weight: 800; margin: 0 0 0.5rem; line-height: 1.2;">My Bookings & Tickets</h1>
                <p style="font-size: 1rem; color: #CBD5E1; margin: 0;">Access your digital tickets, download branded QR entry passes and review booking history.</p>
            </div>
            <div>
                <a href="<?php echo esc_url(home_url('/explore-events')); ?>" class="ep-btn ep-btn-primary ep-btn-sm">
                    <span>Find More Events</span>
                </a>
            </div>
        </div>
    </div>
</div>

<div class="container" style="padding: 3.5rem 1.5rem 5rem;">
    <?php if ( isset($_GET['email_verified']) ) : ?>
        <div class="no-print" style="background: #ECFDF5; border: 1px solid #10B981; color: #065F46; padding: 1rem 1.5rem; border-radius: 12px; font-size: 0.95rem; margin-bottom: 1.5rem; display: flex; align-items: center; gap: 0.75rem;">
            <span style="font-size: 1.25rem;">✓</span>
            <div>
                <strong>Email Address Verified!</strong>
                <p style="margin: 0.2rem 0 0; font-size: 0.85rem;">Your email address (<strong><?php echo esc_html($user_email); ?></strong>) is verified. All digital tickets and security receipts are protected.</p>
            </div>
        </div>
    <?php endif; ?>

    <?php if ( isset($_GET['payment_declined']) ) : ?>
        <div class="no-print" style="background: #FEF2F2; border: 1px solid #FCA5A5; color: #991B1B; padding: 1.15rem 1.5rem; border-radius: 14px; font-size: 0.95rem; margin-bottom: 1.5rem; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 0.75rem; box-shadow: 0 4px 14px rgba(239,68,68,0.12);">
            <div style="display: flex; align-items: center; gap: 0.85rem;">
                <span style="font-size: 1.6rem;">🚫</span>
                <div>
                    <strong style="color: #991B1B; font-size: 1rem;">Payment Declined (3D-Secure Authentication Failed)</strong>
                    <p style="margin: 0.2rem 0 0; font-size: 0.85rem; color: #7F1D1D; line-height: 1.4;">The transaction was rejected by your issuing bank switch because the One-Time Passcode (OTP) was invalid. No funds were debited, and no event tickets were issued.</p>
                </div>
            </div>
            <a href="<?php echo esc_url(home_url('/explore-events')); ?>" class="ep-btn ep-btn-sm" style="background: #991B1B; color: #ffffff; border: none; font-weight: 700; padding: 0.6rem 1.2rem; border-radius: 8px;">
                Try Another Event &rarr;
            </a>
        </div>
    <?php endif; ?>

    <?php if ( isset($_GET['payment_cancelled']) ) : ?>
        <div class="no-print" style="background: #FFFBEB; border: 1px solid #FCD34D; color: #92400E; padding: 1.15rem 1.5rem; border-radius: 14px; font-size: 0.95rem; margin-bottom: 1.5rem; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 0.75rem;">
            <div style="display: flex; align-items: center; gap: 0.85rem;">
                <span style="font-size: 1.6rem;">⚠️</span>
                <div>
                    <strong style="color: #78350F; font-size: 1rem;">Checkout Cancelled</strong>
                    <p style="margin: 0.2rem 0 0; font-size: 0.85rem; color: #92400E;">You cancelled the 3D-Secure payment session. The order has been marked as cancelled and reserved ticket inventory returned to the pool.</p>
                </div>
            </div>
            <a href="<?php echo esc_url(home_url('/explore-events')); ?>" class="ep-btn ep-btn-sm" style="background: #0B1B3D; color: #00E5FF; border: none; font-weight: 700;">
                Return to Events &rarr;
            </a>
        </div>
    <?php endif; ?>

    <?php if ( isset($_GET['verify_resent']) ) : ?>
        <div class="no-print" style="background: #F0FDF4; border: 1px solid #86EFAC; color: #166534; padding: 1rem 1.5rem; border-radius: 12px; font-size: 0.95rem; margin-bottom: 1.5rem;">
            ✓ A new email verification link has been dispatched to <strong><?php echo esc_html($user_email); ?></strong>. Please check your inbox.
        </div>
    <?php endif; ?>

    <?php if ( ! $is_email_verified ) : ?>
        <div class="no-print" style="background: #FFFBEB; border: 1px solid #FCD34D; color: #92400E; padding: 1rem 1.5rem; border-radius: 12px; margin-bottom: 1.5rem; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 0.75rem;">
            <div style="display: flex; align-items: center; gap: 0.75rem;">
                <span style="font-size: 1.5rem;">📧</span>
                <div>
                    <strong style="color: #78350F;">Email Verification Pending</strong>
                    <p style="margin: 0.15rem 0 0; font-size: 0.85rem; color: #B45309;">Please verify your email address (<strong><?php echo esc_html($user_email); ?></strong>) to ensure uninterrupted QR ticket pass delivery.</p>
                </div>
            </div>
            <div style="display: flex; gap: 0.5rem; align-items: center;">
                <a href="<?php echo esc_url( wp_nonce_url( add_query_arg('ep_resend_verify', '1', home_url('/customer-dashboard')), 'ep_resend_action', 'ep_rnonce' ) ); ?>" class="ep-btn ep-btn-sm" style="background: #0B1B3D; color: #00E5FF; border: 1px solid rgba(0,229,255,0.4); font-weight: 700;">
                    ✉️ Resend Verification Link
                </a>
            </div>
        </div>
    <?php endif; ?>

    <?php if ( isset($_GET['welcome']) ) : ?>
        <div class="no-print" style="background: #ECFDF5; border: 1px solid #10B981; color: #065F46; padding: 1rem 1.5rem; border-radius: 12px; font-size: 0.95rem; margin-bottom: 2rem; display: flex; align-items: center; justify-content: space-between;">
            <div>
                <strong>🎉 Welcome to EventPass Namibia, <?php echo esc_html($full_name); ?>!</strong>
                <p style="margin: 0.2rem 0 0; font-size: 0.85rem;">Your customer account is now fully active. You can browse live events and reserve secure QR passes.</p>
            </div>
            <a href="<?php echo esc_url(home_url('/explore-events')); ?>" class="ep-btn ep-btn-primary ep-btn-sm" style="background: #059669; border-color: #059669;">
                <span>Browse Events &rarr;</span>
            </a>
        </div>
    <?php endif; ?>

    <div class="ep-cust-dash-grid" style="display: grid; grid-template-columns: 280px 1fr; gap: 2.5rem; align-items: start;">
        <!-- Left Sidebar: Authenticated User Profile -->
        <div class="ep-dashboard-sidebar no-print" style="background: #ffffff; border: 1px solid var(--ep-slate-200); border-radius: var(--ep-radius-lg); padding: 1.75rem; box-shadow: var(--ep-shadow-sm);">
            <div style="text-align: center; padding-bottom: 1.5rem; border-bottom: 1px solid var(--ep-slate-100); margin-bottom: 1.5rem;">
                <div style="width: 72px; height: 72px; border-radius: 50%; background: linear-gradient(135deg, var(--ep-navy) 0%, var(--ep-teal-dark) 100%); color: #fff; display: flex; align-items: center; justify-content: center; font-size: 1.75rem; font-weight: 800; margin: 0 auto 0.75rem;">
                    <?php echo esc_html( $initials ); ?>
                </div>
                <h3 style="font-size: 1.15rem; font-weight: 800; color: var(--ep-navy); margin: 0;"><?php echo esc_html( $full_name ); ?></h3>
                <span style="font-size: 0.85rem; color: var(--ep-slate-600); display: block; word-break: break-all;"><?php echo esc_html( $user_email ); ?></span>
                <span style="font-size: 0.8rem; color: var(--ep-slate-500); display: block; margin-top: 0.2rem;">📱 <?php echo esc_html( $phone_number ); ?></span>
                <?php if ( $is_email_verified ) : ?>
                    <span style="display: inline-block; margin-top: 0.5rem; background: rgba(16,185,129,0.1); color: var(--ep-success); font-size: 0.75rem; font-weight: 700; padding: 0.2rem 0.6rem; border-radius: 9999px;">✓ Verified Account</span>
                <?php else : ?>
                    <span style="display: inline-block; margin-top: 0.5rem; background: rgba(245,158,11,0.15); color: #B45309; font-size: 0.75rem; font-weight: 700; padding: 0.2rem 0.6rem; border-radius: 9999px;">⏳ Pending Email Verification</span>
                <?php endif; ?>
            </div>

            <ul style="list-style: none; display: flex; flex-direction: column; gap: 0.5rem; padding: 0; margin: 0;">
                <li><a href="#tickets" style="display: block; padding: 0.6rem 1rem; border-radius: 6px; background: rgba(0,180,216,0.1); color: var(--ep-teal-dark); font-weight: 700;">🎟️ My Digital Tickets (<?php echo count($user_tickets); ?>)</a></li>
                <li><a href="#receipts" style="display: block; padding: 0.6rem 1rem; border-radius: 6px; color: var(--ep-slate-600); font-weight: 500;">🧾 Order Receipts (<?php echo count($user_orders); ?>)</a></li>
                <li><a href="#profile" style="display: block; padding: 0.6rem 1rem; border-radius: 6px; color: var(--ep-slate-600); font-weight: 500;">⚙️ Account Details</a></li>
                <li><a href="<?php echo esc_url(home_url('/explore-events')); ?>" style="display: block; padding: 0.6rem 1rem; border-radius: 6px; color: var(--ep-slate-600); font-weight: 500;">🔍 Discover Events</a></li>
                <li><a href="<?php echo esc_url(home_url('/contact-us')); ?>" style="display: block; padding: 0.6rem 1rem; border-radius: 6px; color: var(--ep-slate-600); font-weight: 500;">💬 Attendee Support</a></li>
                <li><a href="<?php echo esc_url( wp_logout_url( home_url('/login?loggedout=1') ) ); ?>" style="display: block; padding: 0.6rem 1rem; border-radius: 6px; color: var(--ep-danger); font-weight: 600;">🚪 Sign Out</a></li>
            </ul>
        </div>

        <!-- Right Main Panel: Digital Passes -->
        <div class="ep-dashboard-content">
            <h2 id="tickets" class="no-print" style="font-size: 1.5rem; font-weight: 800; color: var(--ep-navy); margin-bottom: 1.5rem; display: flex; align-items: center; gap: 0.5rem;">
                <span>🎟️</span> Active Digital Passes & Entry Tickets
            </h2>

            <?php if ( ! empty( $user_tickets ) ) : ?>
                <?php foreach ( $user_tickets as $t_post ) : 
                    $t_id       = $t_post->ID;
                    $ev_id      = get_post_meta( $t_id, '_ep_ticket_event_id', true );
                    $ev_title   = $ev_id ? get_the_title( $ev_id ) : get_the_title( $t_id );
                    $tier_name  = get_post_meta( $t_id, '_ep_ticket_tier', true ) ?: 'General Admission';
                    $token      = get_post_meta( $t_id, '_ep_ticket_token', true ) ?: ('EP-NAM-' . $t_id);
                    $holder     = get_post_meta( $t_id, '_ep_ticket_holder', true ) ?: $full_name;
                    $venue      = get_post_meta( $ev_id, '_ep_event_venue', true ) ?: 'Independence Stadium, Windhoek';
                    $ev_range   = function_exists('eventpass_get_event_date_range') ? eventpass_get_event_date_range($ev_id) : ['start_date' => get_post_meta($ev_id, '_ep_event_date', true), 'end_date' => get_post_meta($ev_id, '_ep_event_date', true), 'is_multi_day' => false, 'display' => (get_post_meta($ev_id, '_ep_event_date', true) ?: 'Upcoming 2026')];
                    $pass_type  = get_post_meta( $t_id, '_ep_ticket_pass_type', true ) ?: 'single_day';
                    $valid_date = get_post_meta( $t_id, '_ep_ticket_valid_date', true ) ?: $ev_range['start_date'];
                    $valid_end  = get_post_meta( $t_id, '_ep_ticket_valid_end_date', true ) ?: $valid_date;
                    $valid_days = intval(get_post_meta( $t_id, '_ep_ticket_valid_days', true ) ?: 1);
                    if ($pass_type === 'all_days') {
                        $event_date = 'All Days: ' . ($ev_range['display'] ?: 'Upcoming 2026');
                    } elseif ($valid_date && $valid_end > $valid_date) {
                        $event_date = sprintf('%s – %s (%d Days)', $valid_date, $valid_end, $valid_days);
                    } else {
                        $event_date = $valid_date ?: ($ev_range['display'] ?: 'Upcoming 2026');
                    }
                    $pass_label = class_exists('TicketPassType') ? TicketPassType::label($pass_type) : 'Single-Day Ticket';
                    $event_time = get_post_meta( $ev_id, '_ep_event_time', true ) ?: '18:00 - 02:00 CAT';
                    $status     = get_post_meta( $t_id, '_ep_ticket_status', true ) ?: TicketStatus::VALID;
                    $qr_svg     = function_exists('eventpass_get_qr_svg') ? eventpass_get_qr_svg($token, 130) : '';

                    $pass_data = [
                        'id'         => $t_id,
                        'eventTitle' => $ev_title,
                        'venue'      => $venue,
                        'date'       => $event_date,
                        'time'       => $event_time,
                        'tier'       => $tier_name,
                        'holder'     => $holder,
                        'token'      => $token,
                        'status'     => $status,
                        'qr_svg'     => $qr_svg,
                    ];
                ?>
                    <!-- Digital Pass Card -->
                    <div class="ep-pass-card no-print" style="background: #ffffff; border: 1px solid var(--ep-slate-200); border-radius: var(--ep-radius-lg); overflow: hidden; margin-bottom: 2rem; box-shadow: var(--ep-shadow-md); display: grid; grid-template-columns: 1.75fr 1fr;">
                        <div style="padding: 2rem; border-right: 2px dashed var(--ep-slate-200); position: relative;">
                            <span class="ep-category-badge" style="position: static; margin-bottom: 0.75rem; display: inline-block;">Official Event Pass</span>
                            <h3 style="font-size: 1.4rem; font-weight: 800; color: var(--ep-navy); margin: 0.25rem 0 0.75rem;">
                                <?php echo esc_html( $ev_title ); ?>
                            </h3>

                            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; margin: 1.25rem 0;">
                                <div>
                                    <span style="font-size: 0.75rem; text-transform: uppercase; color: var(--ep-slate-600); font-weight: 700; display: block;">Date & Time</span>
                                    <strong style="font-size: 0.95rem; color: var(--ep-navy);"><?php echo esc_html( $event_date ); ?></strong>
                                    <small style="display: block; color: #64748B;"><?php echo esc_html( $event_time ); ?></small>
                                </div>
                                <div>
                                    <span style="font-size: 0.75rem; text-transform: uppercase; color: var(--ep-slate-600); font-weight: 700; display: block;">Venue</span>
                                    <strong style="font-size: 0.95rem; color: var(--ep-navy);"><?php echo esc_html( $venue ); ?></strong>
                                </div>
                            </div>

                            <div style="display: flex; gap: 1.5rem; border-top: 1px solid var(--ep-slate-100); padding-top: 1rem; align-items: center; flex-wrap: wrap;">
                                <div>
                                    <span style="font-size: 0.75rem; color: var(--ep-slate-600); display: block;">Tier Category</span>
                                    <strong style="color: var(--ep-teal-dark); font-size: 1rem;"><?php echo esc_html( $tier_name ); ?></strong>
                                </div>
                                <div>
                                    <span style="font-size: 0.75rem; color: var(--ep-slate-600); display: block;">Ticket Holder</span>
                                    <strong style="color: var(--ep-navy); font-size: 1rem;"><?php echo esc_html( $holder ); ?></strong>
                                </div>
                                <div>
                                    <span style="font-size: 0.75rem; color: var(--ep-slate-600); display: block;">Status</span>
                                    <?php if ( $status === TicketStatus::VALID ) : ?>
                                        <span style="color: var(--ep-success); font-weight: 700; font-size: 0.9rem;">● <?php echo esc_html( TicketStatus::label($status) ); ?></span>
                                    <?php else : ?>
                                        <span style="color: var(--ep-danger); font-weight: 700; font-size: 0.9rem;">● <?php echo esc_html( TicketStatus::label($status) ); ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <!-- QR Stub Section -->
                        <div style="background: var(--ep-navy-deep); padding: 2rem 1.5rem; display: flex; flex-direction: column; align-items: center; justify-content: center; text-align: center; color: #ffffff;">
                            <span style="font-size: 0.7rem; text-transform: uppercase; color: var(--ep-cyan); font-weight: 800; letter-spacing: 1px; margin-bottom: 0.75rem;">Gate Check-In QR</span>

                            <div style="margin-bottom: 0.75rem; background: #ffffff; padding: 8px; border-radius: 8px; display: inline-block;">
                                <?php echo $qr_svg; ?>
                            </div>

                            <code style="font-size: 0.85rem; letter-spacing: 1px; color: var(--ep-cyan); font-weight: 700; margin-bottom: 0.75rem;"><?php echo esc_html( $token ); ?></code>

                            <div style="display: flex; gap: 0.5rem; width: 100%;">
                                <button type="button" onclick='showBrandedPassModal(<?php echo wp_json_encode($pass_data); ?>)' class="ep-btn ep-btn-sm" style="background: var(--ep-teal); color: var(--ep-navy-deep); font-weight: 700; font-size: 0.8rem; flex: 1; justify-content: center; border: none; cursor: pointer;">
                                    🎫 View Pass
                                </button>
                                <button type="button" onclick='printPassDirect(<?php echo wp_json_encode($pass_data); ?>)' class="ep-btn ep-btn-sm" style="background: rgba(255,255,255,0.15); color: #ffffff; border: 1px solid rgba(255,255,255,0.25); font-size: 0.8rem; flex: 1; justify-content: center; cursor: pointer;">
                                    🖨️ Print / PDF
                                </button>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php else : ?>
                <!-- Empty State -->
                <div class="no-print" style="background: #ffffff; border: 1px solid var(--ep-slate-200); border-radius: var(--ep-radius-lg); padding: 3.5rem 2rem; text-align: center; margin-bottom: 2rem;">
                    <span style="font-size: 3rem; display: block; margin-bottom: 1rem;">🎫</span>
                    <h3 style="font-size: 1.35rem; font-weight: 800; color: var(--ep-navy); margin: 0 0 0.5rem;">No Active Tickets Found</h3>
                    <p style="color: var(--ep-slate-600); max-width: 460px; margin: 0 auto 1.75rem; font-size: 0.95rem;">
                        You haven't reserved or purchased any event passes yet. Explore upcoming concerts, conferences, and festivals across Namibia.
                    </p>
                    <a href="<?php echo esc_url(home_url('/explore-events')); ?>" class="ep-btn ep-btn-primary ep-btn-md">
                        <span>Browse Available Events &rarr;</span>
                    </a>
                </div>
            <?php endif; ?>

            <!-- Pending EFT Bookings & Proof Submission -->
            <?php
            $pending_eft_orders = array_filter($user_orders, function ($o) {
                $st = get_post_meta($o->ID, '_ep_order_payment_status', true) ?: OrderStatus::PENDING;
                $pm = get_post_meta($o->ID, '_ep_order_payment_method', true) ?: PaymentMethod::EFT;
                return $st === OrderStatus::PENDING && ($pm === PaymentMethod::EFT || $pm === '');
            });
            $eft_bank_cust = function_exists('eventpass_get_eft_bank_details') ? eventpass_get_eft_bank_details() : [
                'bank_name' => 'Nedbank Namibia Limited', 'account_name' => 'VIVRI INVESTMENT CC',
                'account_type' => 'BUSINESS ACCOUNT', 'account_number' => '11990742288',
                'branch_name' => 'INDEPENDENCE', 'branch_code' => '461038', 'swift_code' => 'NEDSNANX',
                'proof_email' => 'sales@eventpass.com.na',
            ];
            ?>
            <?php if ( ! empty($eft_msg) ) : ?>
                <div class="no-print" style="background: #ECFDF5; border: 1px solid #A7F3D0; color: #065F46; border-radius: 10px; padding: 1rem 1.25rem; margin-bottom: 1.5rem; font-weight: 700;">
                    ✅ <?php echo esc_html($eft_msg); ?>
                </div>
            <?php endif; ?>
            <?php if ( ! empty($eft_err) ) : ?>
                <div class="no-print" style="background: #FEF2F2; border: 1px solid #FECACA; color: #991B1B; border-radius: 10px; padding: 1rem 1.25rem; margin-bottom: 1.5rem; font-weight: 700;">
                    ❌ <?php echo esc_html($eft_err); ?>
                </div>
            <?php endif; ?>

            <?php if ( ! empty($pending_eft_orders) ) : ?>
                <div id="pending-eft" class="no-print" style="background: #FFFBEB; border: 1px solid #FDE68A; border-radius: var(--ep-radius-lg); padding: 1.75rem; box-shadow: var(--ep-shadow-sm); margin-bottom: 2rem;">
                    <h3 style="font-size: 1.2rem; font-weight: 800; color: #92400E; margin: 0 0 0.35rem 0;">⏳ Pending Instant EFT Bookings (<?php echo count($pending_eft_orders); ?>)</h3>
                    <p style="font-size: 0.86rem; color: #78350F; margin: 0 0 1.15rem 0; line-height: 1.5;">
                        Transfer to <strong><?php echo esc_html($eft_bank_cust['bank_name']); ?></strong> • Account: <strong><?php echo esc_html($eft_bank_cust['account_name']); ?></strong> • Acc No: <strong><?php echo esc_html($eft_bank_cust['account_number']); ?></strong> (Branch: <?php echo esc_html($eft_bank_cust['branch_name']); ?> / Code: <?php echo esc_html($eft_bank_cust['branch_code']); ?>). Email proof to <a href="mailto:<?php echo esc_attr($eft_bank_cust['proof_email']); ?>" style="color: #0284C7; font-weight: 700;"><?php echo esc_html($eft_bank_cust['proof_email']); ?></a> or submit your EFT reference below:
                    </p>
                    <div style="display: flex; flex-direction: column; gap: 1rem;">
                        <?php foreach ( $pending_eft_orders as $pe ) :
                            $pe_num   = get_post_meta($pe->ID, '_ep_order_number', true) ?: ('EP-' . $pe->ID);
                            $pe_ev    = get_post_meta($pe->ID, '_ep_order_event_id', true);
                            $pe_title = $pe_ev ? get_the_title($pe_ev) : 'EventPass Booking';
                            $pe_tot   = floatval(get_post_meta($pe->ID, '_ep_order_total', true));
                            $pe_ref   = get_post_meta($pe->ID, '_ep_eft_customer_ref', true);
                        ?>
                            <div style="background: #ffffff; border: 1px solid #FDE68A; border-radius: 10px; padding: 1.1rem 1.25rem;">
                                <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem; margin-bottom: 0.75rem;">
                                    <div>
                                        <code style="font-weight: 800; color: #0284C7; font-size: 0.95rem;"><?php echo esc_html($pe_num); ?></code>
                                        <strong style="color: var(--ep-navy); margin-left: 0.5rem;"><?php echo esc_html($pe_title); ?></strong>
                                    </div>
                                    <strong style="color: #047857; font-size: 1rem;">N$ <?php echo number_format($pe_tot, 2); ?></strong>
                                </div>
                                <?php if ( ! empty($pe_ref) ) : ?>
                                    <div style="font-size: 0.85rem; color: #065F46; background: #ECFDF5; padding: 0.5rem 0.75rem; border-radius: 6px; font-weight: 700;">
                                        ✓ EFT Reference Submitted: <code><?php echo esc_html($pe_ref); ?></code> — Awaiting Admin Verification
                                    </div>
                                <?php else : ?>
                                    <form method="POST" style="display: flex; gap: 0.65rem; flex-wrap: wrap; align-items: center;">
                                        <?php wp_nonce_field('ep_submit_eft_proof_action', 'ep_eft_proof_nonce'); ?>
                                        <input type="hidden" name="ep_submit_eft_proof" value="1">
                                        <input type="hidden" name="eft_order_id" value="<?php echo intval($pe->ID); ?>">
                                        <input type="text" name="eft_transaction_ref" required minlength="4" maxlength="30" pattern="[A-Z0-9]{4,30}" title="Uppercase letters (A-Z) and numbers (0-9) only, 4-30 characters" oninput="this.value = this.value.toUpperCase().replace(/[^A-Z0-9]/g, '');" placeholder="Bank EFT Reference (e.g. NED984312)" style="flex: 1; min-width: 200px; padding: 0.55rem 0.8rem; border: 1px solid #CBD5E1; border-radius: 6px; font-size: 0.85rem; text-transform: uppercase;">
                                        <input type="text" name="eft_payment_note" placeholder="Optional note / bank used" style="flex: 1; min-width: 160px; padding: 0.55rem 0.8rem; border: 1px solid #CBD5E1; border-radius: 6px; font-size: 0.85rem;">
                                        <button type="submit" class="ep-btn ep-btn-primary ep-btn-sm">Submit Reference</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Real Order Receipts Table -->
            <div id="receipts" class="no-print" style="background: #ffffff; border: 1px solid var(--ep-slate-200); border-radius: var(--ep-radius-lg); padding: 1.75rem; box-shadow: var(--ep-shadow-sm);">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.25rem;">
                    <div>
                        <h3 style="font-size: 1.2rem; font-weight: 800; color: var(--ep-navy); margin: 0;">Verified Order Receipts</h3>
                        <span style="font-size: 0.8rem; color: #64748B;">Tax invoices and digital settlement records for your bookings</span>
                    </div>
                    <span style="font-size: 0.85rem; font-weight: 700; color: var(--ep-navy);">
                        <?php echo count($user_orders); ?> Order(s)
                    </span>
                </div>

                <div style="overflow-x: auto;">
                    <table style="width: 100%; border-collapse: collapse; font-size: 0.9rem;">
                        <thead>
                            <tr style="border-bottom: 2px solid var(--ep-slate-200); text-align: left; color: var(--ep-slate-600);">
                                <th style="padding: 0.75rem 0.5rem;">Booking Ref</th>
                                <th style="padding: 0.75rem 0.5rem;">Event</th>
                                <th style="padding: 0.75rem 0.5rem;">Date</th>
                                <th style="padding: 0.75rem 0.5rem;">Total</th>
                                <th style="padding: 0.75rem 0.5rem;">Payment</th>
                                <th style="padding: 0.75rem 0.5rem;">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ( ! empty($user_orders) ) : ?>
                                <?php foreach ( $user_orders as $ord ) : 
                                    $ord_id     = $ord->ID;
                                    $ord_num    = get_post_meta($ord_id, '_ep_order_number', true) ?: ('EP-' . $ord_id);
                                    $ord_ev_id  = get_post_meta($ord_id, '_ep_order_event_id', true);
                                    $ord_title  = $ord_ev_id ? get_the_title($ord_ev_id) : 'Namibia Event Pass';
                                    $ord_date   = get_the_date('M j, Y H:i', $ord_id);
                                    $ord_total  = floatval(get_post_meta($ord_id, '_ep_order_total', true));
                                    $ord_status = get_post_meta($ord_id, '_ep_order_payment_status', true) ?: OrderStatus::PENDING;
                                    $ord_method = get_post_meta($ord_id, '_ep_order_payment_method', true) ?: PaymentMethod::FINATIC;
                                ?>
                                    <tr style="border-bottom: 1px solid var(--ep-slate-100);">
                                        <td style="padding: 1rem 0.5rem;"><strong><code><?php echo esc_html($ord_num); ?></code></strong></td>
                                        <td style="padding: 1rem 0.5rem; color: var(--ep-navy); font-weight: 600;"><?php echo esc_html($ord_title); ?></td>
                                        <td style="padding: 1rem 0.5rem; color: var(--ep-slate-600);"><?php echo esc_html($ord_date); ?></td>
                                        <td style="padding: 1rem 0.5rem; font-weight: 800; color: var(--ep-navy);">N$ <?php echo number_format($ord_total, 2); ?></td>
                                        <td style="padding: 1rem 0.5rem;"><small style="color: var(--ep-slate-600); font-weight: 600;"><?php echo esc_html(PaymentMethod::label($ord_method)); ?></small></td>
                                        <td style="padding: 1rem 0.5rem;">
                                            <?php if (OrderStatus::isPaid($ord_status)) : ?>
                                                <span style="background: #ECFDF5; color: #065F46; padding: 3px 9px; border-radius: 999px; font-weight: 700; font-size: 11px;">✓ <?php echo esc_html(strtoupper(OrderStatus::label($ord_status))); ?></span>
                                            <?php elseif ($ord_status === OrderStatus::REFUNDED) : ?>
                                                <span style="background: #FEE2E2; color: #991B1B; padding: 3px 9px; border-radius: 999px; font-weight: 700; font-size: 11px;">✕ <?php echo esc_html(strtoupper(OrderStatus::label($ord_status))); ?></span>
                                            <?php elseif ($ord_status === OrderStatus::PARTIALLY_REFUNDED) : 
                                                $ref_amt = floatval(get_post_meta($ord_id, '_ep_order_refunded_amount', true));
                                            ?>
                                                <span style="background: #EEF2FF; color: #4338CA; padding: 3px 9px; border-radius: 999px; font-weight: 700; font-size: 11px;" title="Refunded: N$ <?php echo number_format($ref_amt, 2); ?>">
                                                    ↩ <?php echo esc_html(strtoupper(OrderStatus::label($ord_status))); ?> (-N$ <?php echo number_format($ref_amt, 2); ?>)
                                                </span>
                                            <?php elseif ($ord_status === OrderStatus::CANCELLED) : ?>
                                                <span style="background: #F1F5F9; color: #475569; padding: 3px 9px; border-radius: 999px; font-weight: 700; font-size: 11px;">⊘ <?php echo esc_html(strtoupper(OrderStatus::label($ord_status))); ?></span>
                                            <?php elseif ($ord_status === OrderStatus::FAILED || $ord_status === OrderStatus::DECLINED) : ?>
                                                <span style="background: #FEF2F2; color: #DC2626; padding: 3px 9px; border-radius: 999px; font-weight: 700; font-size: 11px;">✕ <?php echo esc_html(strtoupper(OrderStatus::label($ord_status))); ?></span>
                                            <?php else : ?>
                                                <span style="background: #FFFBEB; color: #92400E; padding: 3px 9px; border-radius: 999px; font-weight: 700; font-size: 11px;">⏳ <?php echo esc_html(strtoupper(OrderStatus::label($ord_status))); ?></span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else : ?>
                                <tr style="border-bottom: 1px solid var(--ep-slate-100);">
                                    <td colspan="6" style="padding: 2rem 0.5rem; text-align: center; color: var(--ep-slate-500); font-style: italic;">
                                        No transaction receipts found for your account.
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Account Details / Profile Management (SOW 4.2) -->
            <div id="profile" class="no-print" style="background: #ffffff; border: 1px solid var(--ep-slate-200); border-radius: var(--ep-radius-lg); padding: 1.75rem; box-shadow: var(--ep-shadow-sm); margin-top: 2rem;">
                <h3 style="font-size: 1.25rem; font-weight: 800; color: var(--ep-navy); margin: 0 0 0.35rem 0;">Account Details &amp; Profile</h3>
                <p style="font-size: 0.88rem; color: var(--ep-slate-600); margin: 0 0 1.25rem 0;">Update your contact details or change your EventPass password.</p>

                <?php if ( ! empty($profile_msg) ) : ?>
                    <div style="background: #ECFDF5; border: 1px solid #10B981; color: #065F46; padding: 0.75rem 1rem; border-radius: 8px; margin-bottom: 1rem; font-size: 0.9rem; font-weight: 600;">
                        ✅ <?php echo esc_html($profile_msg); ?>
                    </div>
                <?php elseif ( ! empty($profile_err) ) : ?>
                    <div style="background: #FEF2F2; border: 1px solid #FCA5A5; color: #991B1B; padding: 0.75rem 1rem; border-radius: 8px; margin-bottom: 1rem; font-size: 0.9rem; font-weight: 600;">
                        ⚠️ <?php echo esc_html($profile_err); ?>
                    </div>
                <?php endif; ?>

                <form method="POST" action="#profile">
                    <?php wp_nonce_field('ep_cust_profile_action', 'ep_cust_profile_nonce'); ?>
                    <input type="hidden" name="ep_cust_profile_action" value="1">
                    <div class="ep-form-grid-2" style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; margin-bottom: 1rem;">
                        <div>
                            <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">Full Name *</label>
                            <input type="text" name="profile_full_name" required value="<?php echo esc_attr($full_name); ?>" style="width: 100%; padding: 0.65rem 0.9rem; border: 1px solid var(--ep-slate-200); border-radius: 8px; font-size: 0.92rem;">
                        </div>
                        <div>
                            <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">Mobile Phone (+264)</label>
                            <input type="tel" id="ep_profile_phone" name="profile_phone" value="<?php echo esc_attr($phone_number === '+264 (Unspecified)' ? '+264 ' : $phone_number); ?>" placeholder="+264 81 123 4567" pattern="^\+264[\s\-0-9]{8,14}$" maxlength="18" title="Namibian phone number only: +264 followed by 8 or 9 digits (e.g. +264 81 123 4567)" oninput="epNormalizeNamibiaPhoneInput(this)" onblur="epNormalizeNamibiaPhoneInput(this)" style="width: 100%; padding: 0.65rem 0.9rem; border: 1px solid var(--ep-slate-200); border-radius: 8px; font-size: 0.92rem;">
                            <small id="ep_profile_phone_hint" style="display: block; margin-top: 0.25rem; font-size: 0.74rem; color: #64748B;">Namibia country code (+264) only — e.g. +264 81 123 4567</small>
                        </div>
                    </div>
                    <div class="ep-form-grid-2" style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; margin-bottom: 1.25rem;">
                        <div>
                            <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">Email Address (Verified)</label>
                            <input type="email" value="<?php echo esc_attr($user_email); ?>" disabled style="width: 100%; padding: 0.65rem 0.9rem; border: 1px solid var(--ep-slate-200); border-radius: 8px; font-size: 0.92rem; background: #F8FAFC; color: #64748B;">
                        </div>
                        <div>
                            <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">New Password (Optional)</label>
                            <input type="password" name="profile_new_password" minlength="8" placeholder="Leave blank to keep current" style="width: 100%; padding: 0.65rem 0.9rem; border: 1px solid var(--ep-slate-200); border-radius: 8px; font-size: 0.92rem;">
                        </div>
                    </div>
                    <button type="submit" class="ep-btn ep-btn-primary ep-btn-sm">
                        <span>💾 Save Account Details</span>
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Modal: Branded Printable/Downloadable Ticket Pass (Sprint 3) -->
<div id="epBrandedPassModal" class="no-print" style="display: none; position: fixed; inset: 0; z-index: 9999; background: rgba(6, 14, 32, 0.85); backdrop-filter: blur(8px); align-items: center; justify-content: center; padding: 1.5rem; overflow-y: auto;">
    <div style="background: #ffffff; border-radius: 20px; max-width: 600px; width: 100%; max-height: 92vh; overflow-y: auto; padding: 0; box-shadow: 0 25px 60px rgba(0,0,0,0.4); position: relative; border: 2px solid var(--ep-teal);">
        <button type="button" onclick="document.getElementById('epBrandedPassModal').style.display='none';" style="position: absolute; top: 1rem; right: 1rem; z-index: 10; background: #F1F5F9; border: none; width: 36px; height: 36px; border-radius: 50%; font-size: 1.25rem; font-weight: 700; cursor: pointer; color: #475569; display: flex; align-items: center; justify-content: center;">&times;</button>

        <!-- Printable Pass Card Content Container -->
        <div id="brandedPassModalBody" style="padding: 2rem;">
            <!-- Injected via showBrandedPassModal(passData) -->
        </div>

        <!-- Action Footer -->
        <div style="background: #F8FAFC; border-top: 1px solid #E2E8F0; padding: 1rem 1.5rem; display: flex; justify-content: space-between; align-items: center; border-radius: 0 0 18px 18px;">
            <button type="button" onclick="document.getElementById('epBrandedPassModal').style.display='none';" class="ep-btn ep-btn-outline ep-btn-sm" style="border-color: #CBD5E1;">Close</button>
            <button type="button" onclick="window.print()" class="ep-btn ep-btn-primary ep-btn-sm" style="background: var(--ep-navy-deep); border-color: var(--ep-navy-deep);">
                <span>🖨️ Print Ticket / Download PDF</span>
            </button>
        </div>
    </div>
</div>

<!-- Isolated Container for Direct Print -->
<div id="printPassContainer" style="display: none;"></div>

<script>
function epNormalizeNamibiaPhoneInput(el) {
    if (!el) return;
    const hint = document.getElementById('ep_profile_phone_hint');
    let raw = el.value.trim();
    if (raw === '' || raw === '+') {
        el.value = '+264 ';
        el.setCustomValidity('');
        return;
    }
    const compact = raw.replace(/[\s\-]+/g, '');
    if (compact.startsWith('+') && !compact.startsWith('+264')) {
        el.setCustomValidity('Only Namibian (+264) numbers are allowed.');
        if (hint) { hint.style.color = '#DC2626'; hint.textContent = 'Only Namibian country code (+264) is supported.'; }
        return;
    }
    let digits = compact.replace(/^\+/, '');
    if (digits.startsWith('264264')) {
        digits = digits.slice(3);
    }
    let local = digits.startsWith('264') ? digits.slice(3) : (digits.startsWith('0') ? digits.slice(1) : digits);
    local = local.replace(/[^0-9]/g, '').slice(0, 9);
    el.value = '+264 ' + local;
    if (local.length > 0 && (local.length < 8 || local.length > 9)) {
        el.setCustomValidity('Enter 8 or 9 digits after +264 (e.g. +264 81 123 4567).');
        if (hint) { hint.style.color = '#DC2626'; hint.textContent = 'Enter 8 or 9 digits after +264 (e.g. +264 81 123 4567).'; }
    } else {
        el.setCustomValidity('');
        if (hint) { hint.style.color = '#64748B'; hint.textContent = 'Namibia country code (+264) only — e.g. +264 81 123 4567'; }
    }
}

function showBrandedPassModal(p) {
    const body = document.getElementById('brandedPassModalBody');
    body.innerHTML = renderPassTemplate(p);

    // Also populate direct print container
    document.getElementById('printPassContainer').innerHTML = renderPassTemplate(p);
    document.getElementById('epBrandedPassModal').style.display = 'flex';
}

function printPassDirect(p) {
    document.getElementById('printPassContainer').innerHTML = renderPassTemplate(p);
    window.print();
}

function renderPassTemplate(p) {
    return `
        <div style="border: 2px solid #0B1B3D; border-radius: 16px; overflow: hidden; background: #ffffff; color: #0B1B3D; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;">
            <!-- Header Bar -->
            <div style="background: #0B1B3D; color: #ffffff; padding: 1.25rem 1.5rem; display: flex; justify-content: space-between; align-items: center;">
                <div>
                    <span style="font-size: 0.75rem; text-transform: uppercase; color: #38BDF8; letter-spacing: 1.5px; font-weight: 800;">Official Event Pass</span>
                    <h2 style="margin: 0.2rem 0 0; font-size: 1.35rem; font-weight: 900; color: #ffffff;">EVENTPASS NAMIBIA</h2>
                </div>
                <div style="text-align: right;">
                    <span style="display: inline-block; background: rgba(56, 189, 248, 0.2); color: #38BDF8; padding: 3px 10px; border-radius: 999px; font-weight: 700; font-size: 0.75rem; border: 1px solid rgba(56, 189, 248, 0.4);">
                        ${p.tier}
                    </span>
                </div>
            </div>

            <!-- Event Details -->
            <div style="padding: 1.5rem;">
                <h3 style="font-size: 1.4rem; font-weight: 800; color: #0B1B3D; margin: 0 0 1rem; line-height: 1.3;">
                    ${p.eventTitle}
                </h3>

                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; margin-bottom: 1.25rem; font-size: 0.9rem;">
                    <div>
                        <span style="font-size: 0.75rem; text-transform: uppercase; color: #64748B; font-weight: 700; display: block;">Date & Opening</span>
                        <strong style="color: #0B1B3D;">${p.date}</strong><br>
                        <span style="font-size: 0.8rem; color: #64748B;">${p.time}</span>
                    </div>
                    <div>
                        <span style="font-size: 0.75rem; text-transform: uppercase; color: #64748B; font-weight: 700; display: block;">Venue / Location</span>
                        <strong style="color: #0B1B3D;">${p.venue}</strong>
                    </div>
                </div>

                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; padding-top: 1rem; border-top: 1px dashed #CBD5E1; font-size: 0.9rem;">
                    <div>
                        <span style="font-size: 0.75rem; text-transform: uppercase; color: #64748B; font-weight: 700; display: block;">Ticket Holder</span>
                        <strong style="color: #0B1B3D;">${p.holder}</strong>
                    </div>
                    <div>
                        <span style="font-size: 0.75rem; text-transform: uppercase; color: #64748B; font-weight: 700; display: block;">Ticket Status</span>
                        <span style="color: #059669; font-weight: 800;">● ${p.status.toUpperCase()}</span>
                    </div>
                </div>
            </div>

            <!-- Authentic ISO QR Stub -->
            <div style="background: #0F172A; color: #ffffff; padding: 1.5rem; text-align: center; border-top: 2px dashed #334155;">
                <span style="font-size: 0.7rem; text-transform: uppercase; color: #38BDF8; font-weight: 800; letter-spacing: 1.5px; display: block; margin-bottom: 0.75rem;">
                    ISO/IEC 18004 Authentic Optical Gate Pass
                </span>

                <div style="background: #ffffff; padding: 10px; border-radius: 10px; display: inline-block; margin-bottom: 0.75rem;">
                    ${p.qr_svg}
                </div>

                <div style="font-family: monospace; font-size: 1.1rem; font-weight: 800; color: #F59E0B; letter-spacing: 2px; margin-bottom: 0.5rem;">
                    ${p.token}
                </div>

                <small style="color: #94A3B8; font-size: 0.75rem; display: block;">
                    Present this pass to gate stewards for barcode/optical scanning. Non-transferable once checked in.
                </small>
            </div>
        </div>
    `;
}
</script>

<?php
get_footer();
