<?php
/**
 * Template Name: Admin Dashboard
 *
 * SOW Module 12: Centralized Administrator Command Hub
 *
 * @package EventPass_Namibia
 */

// 1. Strict Administrator RBAC Guard
if (!is_user_logged_in()) {
    wp_redirect(home_url('/login?redirect_to=' . urlencode(home_url('/admin-dashboard'))));
    exit;
}

if (!current_user_can('manage_options')) {
    $current_u   = wp_get_current_user();
    $logout_url  = wp_logout_url(home_url('/login?redirect_to=' . urlencode(home_url('/admin-dashboard'))));
    $user_label  = esc_html($current_u->display_name ?: $current_u->user_login);
    $user_email  = esc_html($current_u->user_email);

    wp_die(
        '<div style="max-width:600px; margin:80px auto; font-family:-apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, sans-serif; text-align:center; padding:40px; background:#fff; border-radius:12px; box-shadow:0 10px 25px rgba(0,0,0,0.1); border:1px solid #E2E8F0;">
            <div style="font-size:3rem; margin-bottom:1rem;">🔒</div>
            <h1 style="color:#0B1B3D; font-size:1.6rem; font-weight:800; margin-bottom:0.5rem;">Administrator Access Required</h1>
            <p style="color:#64748B; font-size:1rem; line-height:1.6; margin-bottom:0.75rem;">
                You are currently signed in as <strong>' . $user_label . '</strong> (' . $user_email . ').
            </p>
            <p style="color:#64748B; font-size:0.95rem; line-height:1.6; margin-bottom:1.75rem;">
                This portal is strictly reserved for EventPass compliance and platform administrators. To access this dashboard, please sign in with an Administrator account (e.g. username: <code>admin</code>).
            </p>
            <div style="display:flex; justify-content:center; gap:12px; flex-wrap:wrap;">
                <a href="' . esc_url($logout_url) . '" style="background:#0B1B3D; color:#fff; padding:10px 22px; border-radius:6px; text-decoration:none; font-weight:700; font-size:0.95rem;">Sign Out &amp; Log In as Admin</a>
                <a href="' . esc_url(home_url('/customer-dashboard')) . '" style="background:#00B4D8; color:#fff; padding:10px 22px; border-radius:6px; text-decoration:none; font-weight:700; font-size:0.95rem;">Return to Customer Dashboard</a>
            </div>
        </div>',
        'Administrator Access Required',
        ['response' => 403]
    );
}

$current_admin = wp_get_current_user();
$action_msg  = '';
$action_type = 'success';

// 2. Process Moderation and Administrative Actions (POST / GET with Nonce)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ep_admin_nonce'])) {
    if (!wp_verify_nonce($_POST['ep_admin_nonce'], 'ep_admin_action')) {
        $action_msg  = 'Security verification failed. Session expired.';
        $action_type = 'error';
    } else {
        $admin_action = sanitize_text_field($_POST['ep_admin_action'] ?? '');

        // A. Event Approval
        if ($admin_action === 'approve_event') {
            $ev_id = intval($_POST['event_id'] ?? 0);
            if ($ev_id > 0 && get_post_type($ev_id) === 'ep_event') {
                wp_update_post([
                    'ID'          => $ev_id,
                    'post_status' => 'publish',
                ]);
                $ev_title = get_the_title($ev_id);
                $action_msg = "Event \"{$ev_title}\" has been approved and published live!";
            }
        }

        // B. Event Rejection
        elseif ($admin_action === 'reject_event') {
            $ev_id = intval($_POST['event_id'] ?? 0);
            if ($ev_id > 0 && get_post_type($ev_id) === 'ep_event') {
                wp_update_post([
                    'ID'          => $ev_id,
                    'post_status' => 'draft',
                ]);
                $ev_title = get_the_title($ev_id);
                $action_msg = "Event \"{$ev_title}\" has been returned to draft status.";
                $action_type = 'warning';
            }
        }

        // C. Organiser Application Approval
        elseif ($admin_action === 'approve_organiser') {
            $app_id = intval($_POST['app_id'] ?? 0);
            if ($app_id > 0 && get_post_type($app_id) === 'ep_organizer_app') {
                update_post_meta($app_id, '_ep_app_status', 'approved');
                wp_update_post(['ID' => $app_id, 'post_status' => 'publish']);
                
                $org_email = sanitize_email(get_post_meta($app_id, '_ep_org_email', true));
                $org_name  = sanitize_text_field(get_post_meta($app_id, '_ep_org_name', true));
                $contact   = sanitize_text_field(get_post_meta($app_id, '_ep_org_contact', true));
                $phone     = sanitize_text_field(get_post_meta($app_id, '_ep_org_phone', true));
                $town      = sanitize_text_field(get_post_meta($app_id, '_ep_org_town', true));
                $bank      = sanitize_text_field(get_post_meta($app_id, '_ep_org_bank', true));

                $assigned_user_id = 0;
                $credentials = [];

                if (!empty($org_email)) {
                    $user = get_user_by('email', $org_email);
                    if ($user) {
                        // User already exists: promote with official event_organiser role
                        $user->add_role('event_organiser');
                        $user->add_role('ep_organiser'); // legacy fallback
                        update_user_meta($user->ID, '_ep_is_organiser', 1);
                        update_user_meta($user->ID, '_ep_organiser_status', 'approved');
                        if (!empty($bank)) {
                            update_user_meta($user->ID, '_ep_bank_name', $bank);
                        }
                        $assigned_user_id = $user->ID;
                    } else {
                        // Auto-provision a new WordPress organiser user account
                        $base_user = sanitize_user(current(explode('@', $org_email)));
                        if (empty($base_user)) {
                            $base_user = sanitize_user(strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $org_name)));
                        }
                        if (empty($base_user)) {
                            $base_user = 'organiser';
                        }
                        $username = $base_user;
                        $i = 1;
                        while (username_exists($username)) {
                            $username = $base_user . $i;
                            $i++;
                        }

                        // Generate strong temporary password without HTML-significant chars (&, <, >, ", ')
                        $generated_pass = wp_generate_password(14, false, false);
                        $parts = explode(' ', $contact, 2);
                        $first_name = $parts[0] ?? $org_name;
                        $last_name  = $parts[1] ?? '';

                        $new_user_id = wp_insert_user([
                            'user_login'   => $username,
                            'user_email'   => $org_email,
                            'user_pass'    => $generated_pass,
                            'display_name' => $org_name ?: $contact,
                            'first_name'   => $first_name,
                            'last_name'    => $last_name,
                            'role'         => 'event_organiser',
                        ]);

                        if (!is_wp_error($new_user_id)) {
                            update_user_meta($new_user_id, 'phone_number', $phone);
                            update_user_meta($new_user_id, '_ep_is_organiser', 1);
                            update_user_meta($new_user_id, '_ep_organiser_status', 'approved');
                            update_user_meta($new_user_id, '_ep_org_name', $org_name);
                            update_user_meta($new_user_id, '_ep_org_town', $town);
                            update_user_meta($new_user_id, '_ep_bank_name', $bank);
                            update_post_meta($app_id, '_ep_provisioned_user_id', $new_user_id);
                            
                            $assigned_user_id = $new_user_id;
                            $credentials = [
                                'username'      => $username,
                                'temp_password' => $generated_pass
                            ];
                        }
                    }
                }

                if (class_exists('EventPass_Notification_Engine')) {
                    EventPass_Notification_Engine::notify_organiser_app_status_changed($app_id, 'approved', $credentials);
                }

                $action_msg = "Organiser application approved! Account provisioned with 'event_organiser' role and accreditation email dispatched.";
            }
        }

        // D. Organiser Application Rejection
        elseif ($admin_action === 'reject_organiser') {
            $app_id = intval($_POST['app_id'] ?? 0);
            if ($app_id > 0 && get_post_type($app_id) === 'ep_organizer_app') {
                update_post_meta($app_id, '_ep_app_status', 'rejected');
                wp_update_post(['ID' => $app_id, 'post_status' => 'draft']);

                if (class_exists('EventPass_Notification_Engine')) {
                    EventPass_Notification_Engine::notify_organiser_app_status_changed($app_id, 'rejected');
                }

                $action_msg = "Organiser application rejected.";
                $action_type = 'warning';
            }
        }

        // E. Payout Settlement & Remittance
        elseif ($admin_action === 'process_payout') {
            $payout_id = intval($_POST['payout_id'] ?? 0);
            $eft_ref   = sanitize_text_field($_POST['eft_reference'] ?? '');
            $note      = sanitize_text_field($_POST['admin_note'] ?? 'Disbursed via Namibian EFT');

            if (empty($eft_ref)) {
                $eft_ref = 'EFT-NA-' . strtoupper(wp_generate_password(8, false));
            }

            if (class_exists('EventPass_Payout_Engine')) {
                $res = EventPass_Payout_Engine::process_payout($payout_id, $eft_ref, $note);
                if (!is_wp_error($res)) {
                    $action_msg = "Payout marked as processed! EFT Trace Reference: {$eft_ref}. Organiser has been notified.";
                } else {
                    $action_msg = $res->get_error_message();
                    $action_type = 'error';
                }
            }
        }

        // F. Payout Rejection
        elseif ($admin_action === 'reject_payout') {
            $payout_id = intval($_POST['payout_id'] ?? 0);
            $reason    = sanitize_text_field($_POST['reject_reason'] ?? 'Banking verification mismatch');

            if (class_exists('EventPass_Payout_Engine')) {
                EventPass_Payout_Engine::reject_payout($payout_id, $reason);
                $action_msg = "Payout request rejected. Available funds restored to organiser balance.";
                $action_type = 'warning';
            }
        }

        // F. Brevo Production SMTP Diagnostic Test
        elseif ($admin_action === 'test_brevo_smtp') {
            $test_target = sanitize_email($_POST['test_email'] ?? '');
            if (!empty($test_target) && is_email($test_target)) {
                if (class_exists('EventPass_Brevo_Mailer')) {
                    $test_res = EventPass_Brevo_Mailer::send_test_email($test_target);
                    $action_msg  = $test_res['message'];
                    $action_type = $test_res['success'] ? 'success' : 'error';
                } else {
                    $action_msg  = 'SMTP Mailer class is not loaded.';
                    $action_type = 'error';
                }
            } else {
                $action_msg  = 'Please provide a valid destination email address for SMTP testing.';
                $action_type = 'error';
            }
        }

        // G. Update Production SMTP Credentials
        elseif ($admin_action === 'update_brevo_credentials') {
            $brevo_user = sanitize_text_field($_POST['brevo_user'] ?? '');
            $brevo_key  = sanitize_text_field($_POST['brevo_key'] ?? '');
            $brevo_from = sanitize_email($_POST['brevo_from'] ?? '');
            $brevo_name = sanitize_text_field($_POST['brevo_name'] ?? '');

            if (class_exists('EventPass_Brevo_Mailer')) {
                EventPass_Brevo_Mailer::save_admin_credentials($brevo_user, $brevo_key, $brevo_from, $brevo_name);
                $action_msg  = 'SMTP credentials saved successfully! Outbound emails are now configured.';
                $action_type = 'success';
            }
        }

        // H. Update Platform Commission Rate (SOW Section 10 & Client Commission Engine)
        elseif ($admin_action === 'update_commission_rate') {
            $new_rate = floatval($_POST['default_commission_rate'] ?? 5.0);
            if ($new_rate < 0 || $new_rate > 50) {
                $action_msg  = 'Commission rate must be between 0% and 50%.';
                $action_type = 'error';
            } else {
                $old_rate = floatval(get_option('ep_default_commission_rate', 5.0));
                update_option('ep_default_commission_rate', round($new_rate, 2));

                // SOW Requirement 4: Preserve historical commission rates and change records
                $history = get_option('ep_commission_rate_history', []);
                if (!is_array($history)) $history = [];
                $history[] = [
                    'date'     => current_time('mysql'),
                    'old_rate' => $old_rate,
                    'new_rate' => round($new_rate, 2),
                    'admin'    => $current_user->display_name ?: $current_user->user_login,
                    'note'     => sanitize_text_field($_POST['rate_change_note'] ?? 'Admin adjustment')
                ];
                update_option('ep_commission_rate_history', $history);

                $action_msg  = sprintf('Platform commission rate updated from %.2f%% to %.2f%%. Historical order records are preserved.', $old_rate, $new_rate);
                $action_type = 'success';
            }
        }

        // I. Suspend or Reactivate Organiser Account (SOW Section 4.3 & 10)
        elseif ($admin_action === 'toggle_organiser_status') {
            $target_uid = intval($_POST['organiser_user_id'] ?? 0);
            $new_status = sanitize_key($_POST['new_org_status'] ?? 'suspended');
            if ($target_uid > 0 && in_array($new_status, ['approved', 'suspended'], true)) {
                update_user_meta($target_uid, '_ep_organiser_status', $new_status);
                $u_obj = get_userdata($target_uid);
                $u_label = $u_obj ? ($u_obj->display_name ?: $u_obj->user_login) : ('User #' . $target_uid);
                $action_msg  = ($new_status === 'suspended')
                    ? "Organiser account \"{$u_label}\" has been suspended."
                    : "Organiser account \"{$u_label}\" has been reactivated.";
                $action_type = ($new_status === 'suspended') ? 'warning' : 'success';
            }
        }

        // J. Refund / Void Order & Invalidate Tickets (SOW Section 7 & 10)
        elseif ($admin_action === 'refund_order') {
            $order_id      = intval($_POST['order_id'] ?? 0);
            $refund_type   = sanitize_key($_POST['refund_type'] ?? 'full');
            $custom_amount = (isset($_POST['refund_amount']) && $_POST['refund_amount'] !== '') ? floatval($_POST['refund_amount']) : null;
            $refund_reason = sanitize_text_field($_POST['refund_reason'] ?? 'Admin initiated refund');

            if ($order_id > 0 && get_post_type($order_id) === 'ep_order') {
                $order_total = floatval(get_post_meta($order_id, '_ep_order_total', true));
                $amount_to_refund = ($refund_type === 'partial' && $custom_amount !== null) ? $custom_amount : null;

                if ($refund_type === 'partial' && ($amount_to_refund === null || $amount_to_refund <= 0 || $amount_to_refund >= $order_total)) {
                    $action_msg  = sprintf('Partial refund amount must be greater than N$ 0.00 and less than order total of N$ %.2f.', $order_total);
                    $action_type = 'error';
                } else {
                    $gw_res = class_exists('EventPass_Finatic_Gateway')
                        ? EventPass_Finatic_Gateway::process_refund($order_id, $amount_to_refund, $refund_reason)
                        : new WP_Error('missing_gateway', 'Payment gateway module not loaded.');

                    if (is_wp_error($gw_res)) {
                        $action_msg  = 'Refund failed at payment provider: ' . $gw_res->get_error_message();
                        $action_type = 'error';
                    } else {
                        $target_status = $gw_res['target_status'] ?? ($amount_to_refund ? 'partially_refunded' : 'refunded');
                        update_post_meta($order_id, '_ep_order_payment_status', $target_status);
                        update_post_meta($order_id, '_ep_order_refunded_at', current_time('mysql'));
                        update_post_meta($order_id, '_ep_order_refund_reason', $refund_reason);

                        $ord_num = get_post_meta($order_id, '_ep_order_number', true) ?: ('ORD-' . $order_id);
                        $gw_note = ($gw_res['mode'] === 'live')
                            ? 'Live Finatic Ref: ' . $gw_res['refund_ref']
                            : 'Sandbox Ref: ' . $gw_res['refund_ref'] . ' (Test Mode)';

                        if ($target_status === 'partially_refunded') {
                            $action_msg  = sprintf('Order %s partially refunded (N$ %s) [%s]. Remaining order balance is preserved.', $ord_num, number_format(floatval($gw_res['amount']), 2), $gw_note);
                            $action_type = 'warning';
                        } else {
                            // Full refund: void all issued passes for this order so gate scanner rejects them
                            $order_tickets = get_posts([
                                'post_type'      => 'ep_ticket',
                                'post_status'    => 'publish',
                                'posts_per_page' => -1,
                                'meta_query'     => [
                                    'relation' => 'OR',
                                    ['key' => '_ep_ticket_order_id', 'value' => $order_id],
                                    ['key' => '_ep_order_id', 'value' => $order_id],
                                ],
                            ]);
                            foreach ($order_tickets as $tk) {
                                update_post_meta($tk->ID, '_ep_ticket_status', 'refunded');
                                update_post_meta($tk->ID, '_ep_status', 'refunded');
                            }
                            $action_msg  = sprintf('Order %s fully refunded (N$ %s) [%s] and %d digital pass(es) invalidated.', $ord_num, number_format(floatval($gw_res['amount']), 2), $gw_note, count($order_tickets));
                            $action_type = 'warning';
                        }
                    }
                }
            }
        }

        // K. Create Non-Ticketed Free Public Event (Admin Only)
        elseif ($admin_action === 'create_non_ticketed_event' || $admin_action === 'edit_non_ticketed_event') {
            $is_edit = ($admin_action === 'edit_non_ticketed_event');
            $target_id = $is_edit ? intval($_POST['nt_event_id'] ?? 0) : 0;

            $ev_type     = sanitize_key($_POST['nt_event_type'] ?? 'non_ticketed');
            $ev_type     = ($ev_type === 'ticketed') ? 'ticketed' : 'non_ticketed';
            $ev_title    = sanitize_text_field(trim($_POST['nt_event_title'] ?? ''));
            $ev_desc     = wp_kses_post(trim($_POST['nt_event_description'] ?? ''));
            $ev_cat      = sanitize_text_field(trim($_POST['nt_event_category'] ?? ''));
            $ev_date     = sanitize_text_field(trim($_POST['nt_event_date'] ?? ''));
            $ev_start    = sanitize_text_field(trim($_POST['nt_event_start_time'] ?? '09:00'));
            $ev_end      = sanitize_text_field(trim($_POST['nt_event_end_time'] ?? '17:00'));
            $ev_venue    = sanitize_text_field(trim($_POST['nt_event_venue'] ?? ''));
            $ev_town     = sanitize_text_field(trim($_POST['nt_event_town'] ?? 'windhoek'));
            $ev_address  = sanitize_text_field(trim($_POST['nt_event_address'] ?? ''));
            $ev_contact  = sanitize_text_field(trim($_POST['nt_event_contact'] ?? ''));
            $ev_poster   = esc_url_raw(trim($_POST['nt_event_poster'] ?? ''));
            $ev_status   = ($_POST['nt_event_status'] ?? 'publish') === 'draft' ? 'draft' : 'publish';

            $ev_time_formatted = trim($ev_start . ($ev_end ? ' - ' . $ev_end : '')) . ' CAT';

            if (empty($ev_title) || empty($ev_cat) || empty($ev_date) || empty($ev_venue) || empty($ev_town)) {
                $action_msg  = 'Please fill in all mandatory event fields (Title, Category, Date, Venue, Town).';
                $action_type = 'error';
            } elseif ($is_edit && ($target_id <= 0 || get_post_type($target_id) !== 'ep_event')) {
                $action_msg  = 'Invalid event selected for editing.';
                $action_type = 'error';
            } else {
                if ($is_edit) {
                    $saved_id = wp_update_post([
                        'ID'           => $target_id,
                        'post_title'   => $ev_title,
                        'post_content' => $ev_desc,
                        'post_status'  => $ev_status,
                    ], true);
                } else {
                    $saved_id = wp_insert_post([
                        'post_title'   => $ev_title,
                        'post_content' => $ev_desc,
                        'post_status'  => $ev_status,
                        'post_type'    => 'ep_event',
                        'post_author'  => $current_admin->ID,
                    ], true);
                }

                if (is_wp_error($saved_id)) {
                    $action_msg  = $saved_id->get_error_message();
                    $action_type = 'error';
                } else {
                    // Handle poster upload if provided
                    if (!empty($_FILES['nt_event_poster_file']['name']) && $_FILES['nt_event_poster_file']['error'] === UPLOAD_ERR_OK) {
                        require_once(ABSPATH . 'wp-admin/includes/image.php');
                        require_once(ABSPATH . 'wp-admin/includes/file.php');
                        require_once(ABSPATH . 'wp-admin/includes/media.php');
                        $attach_id = media_handle_upload('nt_event_poster_file', $saved_id);
                        if (!is_wp_error($attach_id)) {
                            $uploaded_url = wp_get_attachment_url($attach_id);
                            if ($uploaded_url) {
                                $ev_poster = $uploaded_url;
                                set_post_thumbnail($saved_id, $attach_id);
                            }
                        }
                    }

                    if (empty($ev_poster)) {
                        $existing_poster = $is_edit ? get_post_meta($saved_id, '_ep_event_poster', true) : '';
                        $ev_poster = $existing_poster ?: (get_template_directory_uri() . '/assets/images/hero/festival-crowd.jpg');
                    }

                    wp_set_object_terms($saved_id, $ev_cat, 'ep_event_category');
                    update_post_meta($saved_id, '_ep_event_type', $ev_type);
                    update_post_meta($saved_id, '_ep_event_date', $ev_date);
                    update_post_meta($saved_id, '_ep_event_start_time', $ev_start);
                    update_post_meta($saved_id, '_ep_event_end_time', $ev_end);
                    update_post_meta($saved_id, '_ep_event_time', $ev_time_formatted);
                    update_post_meta($saved_id, '_ep_event_venue', $ev_venue);
                    if (function_exists('eventpass_assign_event_town')) {
                        eventpass_assign_event_town($saved_id, $ev_town);
                    } else {
                        update_post_meta($saved_id, '_ep_event_town', $ev_town);
                    }
                    update_post_meta($saved_id, '_ep_event_address', $ev_address);
                    update_post_meta($saved_id, '_ep_event_contact', $ev_contact);
                    update_post_meta($saved_id, '_ep_event_poster', $ev_poster);
                    update_post_meta($saved_id, '_ep_event_image', $ev_poster);
                    update_post_meta($saved_id, '_ep_event_organiser', $current_admin->display_name ?: 'EventPass Namibia');

                    if ($ev_type === 'non_ticketed') {
                        // Non-ticketed events never hold ticket tiers, prices, or booking inventory
                        update_post_meta($saved_id, '_ep_ticket_tiers', []);
                        update_post_meta($saved_id, '_ep_min_price', 0);
                    }

                    $action_msg = $is_edit
                        ? sprintf('Public event "%s" updated successfully.', $ev_title)
                        : sprintf('Non-ticketed public event "%s" created (%s).', $ev_title, $ev_status === 'publish' ? 'Published Live' : 'Saved as Draft');
                }
            }
        }

        // L. Toggle Non-Ticketed Event Status (Publish / Draft)
        elseif ($admin_action === 'toggle_non_ticketed_status') {
            $ev_id = intval($_POST['event_id'] ?? 0);
            if ($ev_id > 0 && get_post_type($ev_id) === 'ep_event') {
                $curr_status = get_post_status($ev_id);
                $next_status = ($curr_status === 'publish') ? 'draft' : 'publish';
                wp_update_post(['ID' => $ev_id, 'post_status' => $next_status]);
                $action_msg = sprintf('Event "%s" is now %s.', get_the_title($ev_id), $next_status === 'publish' ? 'Published Live' : 'Draft / Unpublished');
                $action_type = ($next_status === 'publish') ? 'success' : 'warning';
            }
        }

        // M. Delete Non-Ticketed Event
        elseif ($admin_action === 'delete_non_ticketed_event') {
            $ev_id = intval($_POST['event_id'] ?? 0);
            if ($ev_id > 0 && get_post_type($ev_id) === 'ep_event') {
                $ev_title = get_the_title($ev_id);
                wp_trash_post($ev_id);
                $action_msg  = sprintf('Public event "%s" moved to trash.', $ev_title);
                $action_type = 'warning';
            }
        }

        // N. Confirm Pending Instant EFT Payment & Auto-Issue QR Tickets
        elseif ($admin_action === 'confirm_eft_payment') {
            $order_id      = intval($_POST['order_id'] ?? 0);
            $admin_eft_ref = sanitize_text_field(trim($_POST['admin_eft_ref'] ?? ''));
            if ($order_id > 0 && get_post_type($order_id) === 'ep_order') {
                $cur_status = get_post_meta($order_id, '_ep_order_payment_status', true) ?: OrderStatus::PENDING;
                if ($cur_status !== OrderStatus::PENDING) {
                    $action_msg  = 'Order is already processed (status: ' . esc_html(OrderStatus::label($cur_status)) . ').';
                    $action_type = 'warning';
                } else {
                    $ref_valid = true;
                    if (!empty($admin_eft_ref) && function_exists('eventpass_validate_eft_reference')) {
                        $ref_chk = eventpass_validate_eft_reference($admin_eft_ref, $order_id);
                        if (empty($ref_chk['valid'])) {
                            $action_msg  = $ref_chk['error'];
                            $action_type = 'error';
                            $ref_valid   = false;
                        } else {
                            $admin_eft_ref = $ref_chk['normalized'];
                        }
                    }

                    if ($ref_valid) {
                        if (!empty($admin_eft_ref)) {
                            update_post_meta($order_id, '_ep_eft_admin_ref', $admin_eft_ref);
                        }
                        update_post_meta($order_id, '_ep_eft_verified_by', get_current_user_id());
                        update_post_meta($order_id, '_ep_eft_verified_at', current_time('mysql'));
                        update_post_meta($order_id, '_ep_eft_status', EftStatus::VERIFIED);

                        $res = eventpass_complete_order($order_id, PaymentMethod::EFT, ['admin_eft_ref' => $admin_eft_ref]);
                        if (is_wp_error($res)) {
                            $action_msg  = 'Failed to complete EFT order: ' . $res->get_error_message();
                            $action_type = 'error';
                        } else {
                            $ord_num = $res['order_number'] ?? ('EP-' . $order_id);
                            $t_count = is_array($res['tickets'] ?? null) ? count($res['tickets']) : 0;
                            $action_msg  = sprintf('EFT payment confirmed for %s! %d QR-coded ticket(s) automatically issued and emailed to the customer.', $ord_num, $t_count);
                            $action_type = 'success';
                        }
                    }
                }
            }
        }

        // O. Cancel Pending EFT Booking & Release Reserved Tickets
        elseif ($admin_action === 'cancel_eft_payment') {
            $order_id = intval($_POST['order_id'] ?? 0);
            if ($order_id > 0 && get_post_type($order_id) === 'ep_order') {
                $cur_status = get_post_meta($order_id, '_ep_order_payment_status', true) ?: OrderStatus::PENDING;
                if ($cur_status !== OrderStatus::PENDING) {
                    $action_msg  = 'Only pending bookings can be cancelled.';
                    $action_type = 'warning';
                } else {
                    $ord_num = get_post_meta($order_id, '_ep_order_number', true) ?: ('EP-' . $order_id);
                    if (function_exists('eventpass_cancel_order') && eventpass_cancel_order($order_id)) {
                        update_post_meta($order_id, '_ep_eft_status', EftStatus::CANCELLED);
                        if (class_exists('EventPass_Notification_Engine')) {
                            EventPass_Notification_Engine::notify_eft_payment_rejected($order_id);
                        }
                        $action_msg  = sprintf('Pending EFT booking %s cancelled, reserved tickets released, and customer notified.', $ord_num);
                        $action_type = 'warning';
                    } else {
                        $action_msg  = 'Could not cancel booking.';
                        $action_type = 'error';
                    }
                }
            }
        }

        // P. Update Official EFT Bank Account Details
        elseif ($admin_action === 'save_eft_bank_details') {
            $new_bank = [
                'bank_name'      => sanitize_text_field(trim($_POST['eft_bank_name'] ?? '')),
                'account_name'   => sanitize_text_field(trim($_POST['eft_account_name'] ?? '')),
                'account_type'   => sanitize_text_field(trim($_POST['eft_account_type'] ?? '')),
                'account_number' => sanitize_text_field(trim($_POST['eft_account_number'] ?? '')),
                'branch_name'    => sanitize_text_field(trim($_POST['eft_branch_name'] ?? '')),
                'branch_code'    => sanitize_text_field(trim($_POST['eft_branch_code'] ?? '')),
                'swift_code'     => sanitize_text_field(trim($_POST['eft_swift_code'] ?? '')),
                'proof_email'    => sanitize_email(trim($_POST['eft_proof_email'] ?? 'sales@eventpass.com.na')),
            ];
            update_option('ep_eft_bank_details', $new_bank, false);
            $action_msg  = 'Official EFT bank account details updated.';
            $action_type = 'success';
        }

        // Q. Dynamic Town Management (Add, Edit, Approve, Reject, Toggle Active, Safe Delete)
        elseif ($admin_action === 'add_town') {
            $t_name   = sanitize_text_field($_POST['town_name'] ?? '');
            $t_region = sanitize_text_field($_POST['town_region'] ?? '');
            $res = function_exists('eventpass_create_or_submit_town')
                ? eventpass_create_or_submit_town($t_name, $t_region, get_current_user_id(), true)
                : new WP_Error('missing_module', 'Towns module not loaded.');
            if (is_wp_error($res)) {
                $action_msg  = $res->get_error_message();
                $action_type = 'error';
            } else {
                $action_msg  = sprintf('Town "%s" added and approved for immediate use.', $res['display_name']);
                $action_type = 'success';
            }
        } elseif ($admin_action === 'edit_town') {
            $t_id     = intval($_POST['town_term_id'] ?? 0);
            $t_name   = sanitize_text_field($_POST['town_name'] ?? '');
            $t_region = sanitize_text_field($_POST['town_region'] ?? '');
            $res = function_exists('eventpass_update_town')
                ? eventpass_update_town($t_id, $t_name, $t_region)
                : new WP_Error('missing_module', 'Towns module not loaded.');
            if (is_wp_error($res)) {
                $action_msg  = $res->get_error_message();
                $action_type = 'error';
            } else {
                $action_msg  = sprintf('Town "%s" updated successfully.', $t_name);
                $action_type = 'success';
            }
        } elseif ($admin_action === 'approve_town') {
            $t_id = intval($_POST['town_term_id'] ?? 0);
            if ($t_id > 0 && function_exists('eventpass_update_town_status') && eventpass_update_town_status($t_id, TownStatus::APPROVED)) {
                $term = get_term($t_id, 'ep_event_town');
                $action_msg  = sprintf('Town "%s" approved and is now available to all organisers and public filters.', $term ? $term->name : "#{$t_id}");
                $action_type = 'success';
            }
        } elseif ($admin_action === 'reject_town') {
            $t_id = intval($_POST['town_term_id'] ?? 0);
            if ($t_id > 0 && function_exists('eventpass_update_town_status') && eventpass_update_town_status($t_id, TownStatus::REJECTED)) {
                $term = get_term($t_id, 'ep_event_town');
                $action_msg  = sprintf('Town submission "%s" marked as Rejected.', $term ? $term->name : "#{$t_id}");
                $action_type = 'warning';
            }
        } elseif ($admin_action === 'toggle_town_active') {
            $t_id = intval($_POST['town_term_id'] ?? 0);
            if ($t_id > 0 && function_exists('eventpass_update_town_status')) {
                $cur_st = get_term_meta($t_id, '_ep_town_status', true) ?: TownStatus::APPROVED;
                $next_st = ($cur_st === TownStatus::INACTIVE) ? TownStatus::APPROVED : TownStatus::INACTIVE;
                eventpass_update_town_status($t_id, $next_st);
                $term = get_term($t_id, 'ep_event_town');
                $action_msg  = sprintf('Town "%s" is now %s.', $term ? $term->name : "#{$t_id}", TownStatus::label($next_st));
                $action_type = ($next_st === TownStatus::APPROVED) ? 'success' : 'warning';
            }
        } elseif ($admin_action === 'delete_town') {
            $t_id = intval($_POST['town_term_id'] ?? 0);
            $term = $t_id > 0 ? get_term($t_id, 'ep_event_town') : null;
            $t_label = ($term instanceof WP_Term) ? $term->name : "#{$t_id}";
            if ($t_id > 0 && function_exists('eventpass_delete_town_safely') && eventpass_delete_town_safely($t_id)) {
                $action_msg  = sprintf('Town "%s" deleted. Existing event location labels have been safely preserved.', $t_label);
                $action_type = 'warning';
            } else {
                $action_msg  = 'Failed to delete town.';
                $action_type = 'error';
            }
        }
    }
}

// 3. Platform Metric Aggregation
$total_gross_sales = 0.00;
$total_commission  = 0.00;
$total_tickets_sold = 0;

$all_orders = get_posts([
    'post_type'      => 'ep_order',
    'post_status'    => 'publish',
    'posts_per_page' => -1,
]);

$pending_eft_orders = get_posts([
    'post_type'      => 'ep_order',
    'post_status'    => ['pending', 'publish', 'draft'],
    'posts_per_page' => 100,
    'orderby'        => 'date',
    'order'          => 'DESC',
    'meta_query'     => [
        [
            'key'   => '_ep_order_payment_status',
            'value' => OrderStatus::PENDING,
        ],
    ],
]);
$eft_bank_cfg = function_exists('eventpass_get_eft_bank_details') ? eventpass_get_eft_bank_details() : [];
$all_towns = function_exists('eventpass_get_towns') ? eventpass_get_towns() : [];
$pending_towns_count = count(array_filter($all_towns, function ($t) {
    return $t->status === TownStatus::PENDING;
}));

foreach ($all_orders as $ord) {
    $ord_status = get_post_meta($ord->ID, '_ep_order_payment_status', true) ?: 'completed';
    // SOW Section 7: Only settled/active revenue counts toward gross sales
    if ($ord_status !== 'completed' && $ord_status !== 'successful' && $ord_status !== 'partially_refunded') {
        continue;
    }

    $orig_total = floatval(get_post_meta($ord->ID, '_ep_order_total', true));
    $ord_total  = $orig_total;
    $ratio      = 1.0;
    if ($ord_status === 'partially_refunded') {
        $ref_amt   = floatval(get_post_meta($ord->ID, '_ep_order_refunded_amount', true));
        $ord_total = max(0, $orig_total - $ref_amt);
        $ratio     = ($orig_total > 0) ? ($ord_total / $orig_total) : 0.0;
    }
    
    // Accurate commission aggregation (checks _ep_order_commission_amount first to preserve historical rate)
    $comm_amount = get_post_meta($ord->ID, '_ep_order_commission_amount', true);
    if ($comm_amount !== '' && is_numeric($comm_amount)) {
        $comm = round(floatval($comm_amount) * $ratio, 2);
    } else {
        $legacy_comm = get_post_meta($ord->ID, '_ep_order_commission', true);
        if ($legacy_comm !== '' && is_numeric($legacy_comm)) {
            $comm = round(floatval($legacy_comm) * $ratio, 2);
        } else {
            $saved_rate = get_post_meta($ord->ID, '_ep_order_commission_rate', true);
            $rate = ($saved_rate !== '' && is_numeric($saved_rate)) ? floatval($saved_rate) : 5.0;
            $comm = round($ord_total * ($rate / 100), 2);
        }
    }

    // Accurate tickets sold count from issued tickets array or cart items
    $tickets_data = get_post_meta($ord->ID, '_ep_order_tickets', true);
    if (is_array($tickets_data) && !empty($tickets_data)) {
        $ticket_count = count($tickets_data);
    } else {
        $items = get_post_meta($ord->ID, '_ep_order_items', true);
        $ticket_count = 0;
        if (is_array($items)) {
            foreach ($items as $it) {
                $ticket_count += intval($it['quantity'] ?? 1);
            }
        }
        if ($ticket_count === 0) {
            $ticket_count = intval(get_post_meta($ord->ID, '_ep_order_ticket_count', true) ?: 1);
        }
    }

    $total_gross_sales  += $ord_total;
    $total_commission   += $comm;
    $total_tickets_sold += $ticket_count;
}

$published_events_count = wp_count_posts('ep_event')->publish ?? 0;
$pending_events_count   = wp_count_posts('ep_event')->pending ?? 0;

$pending_events = get_posts([
    'post_type'      => 'ep_event',
    'post_status'    => 'pending',
    'posts_per_page' => -1,
    'orderby'        => 'date',
    'order'          => 'DESC',
]);

$pending_organisers = get_posts([
    'post_type'      => 'ep_organizer_app',
    'post_status'    => ['pending', 'draft', 'publish'],
    'posts_per_page' => -1,
    'meta_query'     => [
        [
            'key'     => '_ep_app_status',
            'value'   => 'pending',
            'compare' => '=',
        ],
    ],
]);

$pending_payouts = get_posts([
    'post_type'      => 'ep_payout',
    'post_status'    => ['pending', 'publish', 'draft'],
    'posts_per_page' => -1,
    'meta_query'     => [
        [
            'key'     => '_ep_payout_status',
            'value'   => 'pending',
            'compare' => '=',
        ],
    ],
]);

$recent_orders = get_posts([
    'post_type'      => 'ep_order',
    'post_status'    => 'publish',
    'posts_per_page' => 10,
    'orderby'        => 'date',
    'order'          => 'DESC',
]);

$notification_logs = class_exists('EventPass_Notification_Engine') ? EventPass_Notification_Engine::get_recent_logs(20) : [];
$brevo_diag        = class_exists('EventPass_Brevo_Mailer') ? EventPass_Brevo_Mailer::validate_config() : null;

// Non-Ticketed Free Public Events for Admin Management
$non_ticketed_events = get_posts([
    'post_type'      => 'ep_event',
    'post_status'    => ['publish', 'draft', 'pending'],
    'posts_per_page' => -1,
    'orderby'        => 'date',
    'order'          => 'DESC',
    'meta_query'     => [
        [
            'key'     => '_ep_event_type',
            'value'   => 'non_ticketed',
            'compare' => '=',
        ],
    ],
]);

$admin_categories = function_exists('eventpass_get_event_categories') ? eventpass_get_event_categories(['status' => 'active']) : [];
if (empty($admin_categories)) {
    $terms = get_terms(['taxonomy' => 'ep_event_category', 'hide_empty' => false]);
    if (!is_wp_error($terms)) {
        $admin_categories = $terms;
    }
}
$admin_towns = function_exists('eventpass_get_namibian_towns') ? eventpass_get_namibian_towns() : ['windhoek' => 'Windhoek (Khomas)'];

get_header();
?>

<!-- Admin Dashboard Banner -->
<section style="background: linear-gradient(135deg, #060E20 0%, #0B1B3D 100%); color: #fff; padding: 3.5rem 0 2.5rem; border-bottom: 3px solid var(--ep-teal);">
    <div class="container">
        <div style="display: flex; justify-content: space-between; align-items: flex-end; flex-wrap: wrap; gap: 1.5rem;">
            <div>
                <h1 style="font-size: clamp(2rem, 4vw, 2.8rem); font-weight: 900; line-height: 1.15; margin: 0 0 0.5rem 0;">
                    Platform Governance & Administration
                </h1>
                <p style="color: #94A3B8; font-size: 1.05rem; margin: 0;">
                    Logged in as <strong><?php echo esc_html($current_admin->display_name ?: $current_admin->user_login); ?></strong> (Super Administrator) • <?php echo esc_html(date_i18n('l, j F Y')); ?>
                </p>
            </div>
            <div style="display: flex; gap: 0.75rem; flex-wrap: wrap;">
                <button type="button" onclick="openAdminNonTicketedModal()" class="ep-btn ep-btn-primary ep-btn-sm" style="background: #10B981; border-color: #10B981; font-weight: 800; box-shadow: 0 4px 14px rgba(16,185,129,0.35);">
                    + Add Free Public Event
                </button>
                <a href="<?php echo esc_url(admin_url()); ?>" class="ep-btn ep-btn-sm" style="background: rgba(255,255,255,0.08); color: #fff; border: 1px solid rgba(255,255,255,0.15);" target="_blank">
                    ⚙️ WP Backend &rarr;
                </a>
                <a href="<?php echo esc_url(home_url('/gate-scanner')); ?>" class="ep-btn ep-btn-secondary ep-btn-sm" target="_blank">
                    📲 Gate Scanner &rarr;
                </a>
            </div>
        </div>
    </div>
</section>

<!-- Main Admin Layout -->
<div class="container" style="padding: 3rem 1.5rem 5rem;">

    <!-- Flash Alert Notice -->
    <?php if (!empty($action_msg)) : ?>
        <div style="border-radius: 12px; padding: 1.25rem 1.75rem; margin-bottom: 2rem; display: flex; align-items: center; justify-content: space-between; gap: 1rem; <?php
            echo ($action_type === 'success') ? 'background: rgba(16,185,129,0.1); border: 1px solid rgba(16,185,129,0.3); color: #065F46;' :
                (($action_type === 'warning') ? 'background: rgba(245,158,11,0.1); border: 1px solid rgba(245,158,11,0.3); color: #92400E;' :
                'background: rgba(239,68,68,0.1); border: 1px solid rgba(239,68,68,0.3); color: #991B1B;');
        ?>">
            <div style="font-weight: 700; font-size: 1rem;">
                <?php echo ($action_type === 'success') ? '✅' : (($action_type === 'warning') ? '⚠️' : '❌'); ?> <?php echo esc_html($action_msg); ?>
            </div>
            <button onclick="this.parentElement.remove()" style="background:none; border:none; font-size:1.25rem; cursor:pointer; color:inherit;">&times;</button>
        </div>
    <?php endif; ?>

    <!-- Platform Metric KPI Cards -->
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(230px, 1fr)); gap: 1.25rem; margin-bottom: 3rem;">
        
        <!-- Gross Ticket Sales -->
        <div style="background: #fff; border: 1px solid var(--ep-slate-200); border-radius: 14px; padding: 1.5rem; box-shadow: var(--ep-shadow-sm); border-top: 4px solid var(--ep-teal);">
            <div style="font-size: 0.8rem; font-weight: 800; color: #64748B; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 0.5rem;">
                Gross Marketplace Volume
            </div>
            <div style="font-size: 1.85rem; font-weight: 900; color: var(--ep-navy);">
                N$ <?php echo number_format($total_gross_sales, 2); ?>
            </div>
            <div style="font-size: 0.82rem; color: #10B981; margin-top: 0.4rem; font-weight: 700;">
                All platform orders settled via Finatic
            </div>
        </div>

        <!-- Platform Commissions -->
        <div style="background: #fff; border: 1px solid var(--ep-slate-200); border-radius: 14px; padding: 1.5rem; box-shadow: var(--ep-shadow-sm); border-top: 4px solid #10B981;">
            <div style="font-size: 0.8rem; font-weight: 800; color: #64748B; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 0.5rem;">
                Platform Commission Earned
            </div>
            <div style="font-size: 1.85rem; font-weight: 900; color: #047857;">
                N$ <?php echo number_format($total_commission, 2); ?>
            </div>
            <div style="font-size: 0.82rem; color: #64748B; margin-top: 0.4rem; font-weight: 600;">
                <?php echo number_format(floatval(get_option('ep_default_commission_rate', 5.0)), 2); ?>% Platform Commission Rate
            </div>
        </div>

        <!-- Total Tickets Issued -->
        <div style="background: #fff; border: 1px solid var(--ep-slate-200); border-radius: 14px; padding: 1.5rem; box-shadow: var(--ep-shadow-sm); border-top: 4px solid #6366F1;">
            <div style="font-size: 0.8rem; font-weight: 800; color: #64748B; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 0.5rem;">
                Total Passes Issued
            </div>
            <div style="font-size: 1.85rem; font-weight: 900; color: #4338CA;">
                <?php echo number_format($total_tickets_sold); ?>
            </div>
            <div style="font-size: 0.82rem; color: #64748B; margin-top: 0.4rem; font-weight: 600;">
                Verified QR pass barcodes created
            </div>
        </div>

        <!-- Events & Pending Moderation -->
        <div style="background: #fff; border: 1px solid var(--ep-slate-200); border-radius: 14px; padding: 1.5rem; box-shadow: var(--ep-shadow-sm); border-top: 4px solid #F59E0B;">
            <div style="font-size: 0.8rem; font-weight: 800; color: #64748B; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 0.5rem;">
                Events (Live / Pending)
            </div>
            <div style="font-size: 1.85rem; font-weight: 900; color: var(--ep-navy);">
                <?php echo intval($published_events_count); ?> <span style="font-size: 1.1rem; color: #F59E0B; font-weight: 700;">(<?php echo intval($pending_events_count); ?> pending)</span>
            </div>
            <div style="font-size: 0.82rem; color: #64748B; margin-top: 0.4rem; font-weight: 600;">
                <?php echo count($pending_organisers); ?> organisers &bull; <?php echo count($pending_payouts); ?> payouts pending
            </div>
        </div>

    </div>

    <!-- Administrative Moderation Queues -->
    <div style="display: flex; flex-direction: column; gap: 3rem;">

        <!-- 1. Event Approval Queue -->
        <div style="background: #fff; border: 1px solid var(--ep-slate-200); border-radius: 16px; overflow: hidden; box-shadow: var(--ep-shadow-sm);">
            <div style="padding: 1.5rem 2rem; background: var(--ep-navy-deep); color: #fff; display: flex; justify-content: space-between; align-items: center;">
                <div>
                    <h2 style="font-size: 1.3rem; font-weight: 800; margin: 0 0 0.25rem 0;">Pending Event Approvals (<?php echo count($pending_events); ?>)</h2>
                    <p style="color: #94A3B8; font-size: 0.88rem; margin: 0;">Review promoter submissions before publishing live on the explore page.</p>
                </div>
                <span style="background: rgba(245,158,11,0.2); color: #F59E0B; padding: 4px 12px; border-radius: 20px; font-size: 0.82rem; font-weight: 800;">
                    <?php echo count($pending_events); ?> Awaiting Review
                </span>
            </div>

            <div style="padding: 1.5rem 2rem;">
                <?php if (empty($pending_events)) : ?>
                    <div style="text-align: center; padding: 3rem 1rem; color: #64748B;">
                        <span style="font-size: 2.5rem; display: block; margin-bottom: 0.75rem;">🎉</span>
                        <h4 style="font-size: 1.15rem; font-weight: 800; color: var(--ep-navy); margin-bottom: 0.25rem;">Event Review Queue Clear</h4>
                        <p style="margin: 0; font-size: 0.92rem;">All event submissions have been reviewed and published.</p>
                    </div>
                <?php else : ?>
                    <div style="overflow-x: auto;">
                        <table style="width: 100%; border-collapse: collapse; font-size: 0.92rem; text-align: left;">
                            <thead>
                                <tr style="border-bottom: 2px solid var(--ep-slate-200); color: #64748B; font-size: 0.8rem; text-transform: uppercase;">
                                    <th style="padding: 0.75rem 1rem;">Event & Category</th>
                                    <th style="padding: 0.75rem 1rem;">Organiser</th>
                                    <th style="padding: 0.75rem 1rem;">Date & Venue</th>
                                    <th style="padding: 0.75rem 1rem;">Tiers & Pricing</th>
                                    <th style="padding: 0.75rem 1rem; text-align: right;">Moderation Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($pending_events as $pev) :
                                    $ev_date   = get_post_meta($pev->ID, '_ep_event_date', true) ?: 'Upcoming';
                                    $ev_venue  = get_post_meta($pev->ID, '_ep_event_venue', true) ?: 'Independence Stadium';
                                    $ev_town   = get_post_meta($pev->ID, '_ep_event_town', true) ?: 'Windhoek';
                                    $ev_author = get_userdata($pev->post_author);
                                    $author_name = $ev_author ? ($ev_author->display_name ?: $ev_author->user_login) : 'Organiser #' . $pev->post_author;
                                    $ev_terms  = get_the_terms($pev->ID, 'ep_event_category');
                                    $ev_cat    = (!empty($ev_terms) && !is_wp_error($ev_terms)) ? $ev_terms[0]->name : 'General';
                                    $tiers     = function_exists('eventpass_get_event_tiers') ? eventpass_get_event_tiers($pev->ID) : [];
                                ?>
                                    <tr style="border-bottom: 1px solid var(--ep-slate-200);">
                                        <td style="padding: 1rem;">
                                            <a href="<?php echo esc_url(get_permalink($pev->ID)); ?>" target="_blank" style="font-weight: 800; color: var(--ep-navy); text-decoration: none;">
                                                <?php echo esc_html($pev->post_title); ?> &rarr;
                                            </a>
                                            <div style="font-size: 0.8rem; color: var(--ep-teal-dark); font-weight: 700; margin-top: 2px;">
                                                🏷️ <?php echo esc_html($ev_cat); ?>
                                            </div>
                                        </td>
                                        <td style="padding: 1rem;">
                                            <strong><?php echo esc_html($author_name); ?></strong>
                                            <div style="font-size: 0.8rem; color: #64748B;"><?php echo esc_html($ev_author ? $ev_author->user_email : ''); ?></div>
                                        </td>
                                        <td style="padding: 1rem;">
                                            <div>📅 <?php echo esc_html($ev_date); ?></div>
                                            <div style="font-size: 0.82rem; color: #64748B;">📍 <?php echo esc_html($ev_venue . ', ' . ucfirst($ev_town)); ?></div>
                                        </td>
                                        <td style="padding: 1rem;">
                                            <?php if (!empty($tiers)) : ?>
                                                <?php foreach ($tiers as $tk => $tv) : ?>
                                                    <span style="display:inline-block; font-size:0.75rem; background:#F1F5F9; padding:2px 8px; border-radius:4px; margin:2px;">
                                                        <strong><?php echo esc_html($tv['name']); ?>:</strong> N$ <?php echo floatval($tv['price']); ?> (<?php echo intval($tv['available_quantity']); ?> qty)
                                                    </span>
                                                <?php endforeach; ?>
                                            <?php else : ?>
                                                <span style="color:#94A3B8; font-size:0.8rem;">Standard tiers</span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="padding: 1rem; text-align: right;">
                                            <div style="display: flex; gap: 0.5rem; justify-content: flex-end;">
                                                <form method="POST" action="" style="display: inline;">
                                                    <?php wp_nonce_field('ep_admin_action', 'ep_admin_nonce'); ?>
                                                    <input type="hidden" name="ep_admin_action" value="approve_event">
                                                    <input type="hidden" name="event_id" value="<?php echo esc_attr($pev->ID); ?>">
                                                    <button type="button" class="ep-btn ep-btn-sm" style="background: #10B981; color: #fff; font-weight: 700;" onclick="openAdminConfirmModal(this.form, {
                                                        title: 'Approve Event Live',
                                                        message: 'Are you sure you want to approve <strong><?php echo esc_js($pev->post_title); ?></strong> and publish it live on the EventPass marketplace?',
                                                        confirmText: '✓ Yes, Publish Live',
                                                        theme: 'success',
                                                        icon: '🎉'
                                                    });">
                                                        ✓ Approve Live
                                                    </button>
                                                </form>
                                                <form method="POST" action="" style="display: inline;">
                                                    <?php wp_nonce_field('ep_admin_action', 'ep_admin_nonce'); ?>
                                                    <input type="hidden" name="ep_admin_action" value="reject_event">
                                                    <input type="hidden" name="event_id" value="<?php echo esc_attr($pev->ID); ?>">
                                                    <button type="button" class="ep-btn ep-btn-sm" style="background: rgba(239,68,68,0.1); color: #DC2626; border: 1px solid rgba(239,68,68,0.3); font-weight: 700;" onclick="openAdminConfirmModal(this.form, {
                                                        title: 'Decline Event Submission',
                                                        message: 'Are you sure you want to decline <strong><?php echo esc_js($pev->post_title); ?></strong> and return it to Draft status?',
                                                        confirmText: 'Yes, Return to Draft',
                                                        theme: 'danger',
                                                        icon: '⚠️'
                                                    });">
                                                        Decline
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- 1b. Non-Ticketed Free Public Events Management -->
        <div style="background: #fff; border: 1px solid var(--ep-slate-200); border-radius: 16px; overflow: hidden; box-shadow: var(--ep-shadow-sm);">
            <div style="padding: 1.5rem 2rem; background: linear-gradient(135deg, #064E3B 0%, #0B1B3D 100%); color: #fff; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
                <div>
                    <h2 style="font-size: 1.3rem; font-weight: 800; margin: 0 0 0.25rem 0;">Non-Ticketed Free Public Events (<?php echo count($non_ticketed_events); ?>)</h2>
                    <p style="color: #CBD5E1; font-size: 0.88rem; margin: 0;">Manage free community &amp; town events across Namibia (no tickets, booking, or payment required).</p>
                </div>
                <span style="background: rgba(16,185,129,0.2); color: #6EE7B7; padding: 4px 12px; border-radius: 20px; font-size: 0.82rem; font-weight: 800;">
                    <?php echo count($non_ticketed_events); ?> Public Listing<?php echo count($non_ticketed_events) === 1 ? '' : 's'; ?>
                </span>
            </div>

            <div style="padding: 1.5rem 2rem;">
                <?php if (empty($non_ticketed_events)) : ?>
                    <div style="text-align: center; padding: 2.5rem 1rem; color: #64748B;">
                        <span style="font-size: 2.25rem; display: block; margin-bottom: 0.5rem;">📢</span>
                        <h4 style="font-size: 1.1rem; font-weight: 800; color: var(--ep-navy); margin-bottom: 0.25rem;">No Non-Ticketed Public Events Yet</h4>
                        <p style="margin: 0; font-size: 0.9rem;">Use <strong>"+ Add Free Public Event"</strong> in the top header to publish a free public event in any Namibian town.</p>
                    </div>
                <?php else : ?>
                    <div style="overflow-x: auto;">
                        <table style="width: 100%; border-collapse: collapse; font-size: 0.92rem; text-align: left;">
                            <thead>
                                <tr style="border-bottom: 2px solid var(--ep-slate-200); color: #64748B; font-size: 0.8rem; text-transform: uppercase;">
                                    <th style="padding: 0.75rem 1rem;">Event &amp; Category</th>
                                    <th style="padding: 0.75rem 1rem;">Town &amp; Venue</th>
                                    <th style="padding: 0.75rem 1rem;">Date &amp; Time</th>
                                    <th style="padding: 0.75rem 1rem;">Entry Type</th>
                                    <th style="padding: 0.75rem 1rem;">Status</th>
                                    <th style="padding: 0.75rem 1rem; text-align: right;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($non_ticketed_events as $nt_ev) :
                                    $nt_id      = $nt_ev->ID;
                                    $nt_date    = get_post_meta($nt_id, '_ep_event_date', true) ?: '';
                                    $nt_start   = get_post_meta($nt_id, '_ep_event_start_time', true) ?: '09:00';
                                    $nt_end     = get_post_meta($nt_id, '_ep_event_end_time', true) ?: '17:00';
                                    $nt_time    = get_post_meta($nt_id, '_ep_event_time', true) ?: ($nt_start . ' - ' . $nt_end . ' CAT');
                                    $nt_venue   = get_post_meta($nt_id, '_ep_event_venue', true) ?: '';
                                    $nt_town    = get_post_meta($nt_id, '_ep_event_town', true) ?: 'windhoek';
                                    $nt_addr    = get_post_meta($nt_id, '_ep_event_address', true) ?: '';
                                    $nt_contact = get_post_meta($nt_id, '_ep_event_contact', true) ?: '';
                                    $nt_poster  = get_post_meta($nt_id, '_ep_event_poster', true) ?: get_post_meta($nt_id, '_ep_event_image', true);
                                    $nt_terms   = get_the_terms($nt_id, 'ep_event_category');
                                    $nt_cat_slug = (!empty($nt_terms) && !is_wp_error($nt_terms)) ? $nt_terms[0]->slug : '';
                                    $nt_cat_name = (!empty($nt_terms) && !is_wp_error($nt_terms)) ? $nt_terms[0]->name : 'General';
                                    $nt_edit_payload = [
                                        'id'          => $nt_id,
                                        'event_type'  => 'non_ticketed',
                                        'title'       => $nt_ev->post_title,
                                        'description' => $nt_ev->post_content,
                                        'category'    => $nt_cat_slug,
                                        'date'        => $nt_date,
                                        'start_time'  => $nt_start,
                                        'end_time'    => $nt_end,
                                        'venue'       => $nt_venue,
                                        'town'        => $nt_town,
                                        'address'     => $nt_addr,
                                        'contact'     => $nt_contact,
                                        'poster'      => $nt_poster,
                                        'status'      => $nt_ev->post_status === 'publish' ? 'publish' : 'draft',
                                    ];
                                ?>
                                    <tr style="border-bottom: 1px solid var(--ep-slate-200);">
                                        <td style="padding: 1rem;">
                                            <a href="<?php echo esc_url(get_permalink($nt_id)); ?>" target="_blank" style="font-weight: 800; color: var(--ep-navy); text-decoration: none;">
                                                <?php echo esc_html($nt_ev->post_title); ?> &rarr;
                                            </a>
                                            <div style="font-size: 0.8rem; color: var(--ep-teal-dark); font-weight: 700; margin-top: 2px;">
                                                🏷️ <?php echo esc_html($nt_cat_name); ?>
                                            </div>
                                        </td>
                                        <td style="padding: 1rem;">
                                            <strong style="color: var(--ep-navy);"><?php echo esc_html(ucwords(str_replace('-', ' ', $nt_town))); ?></strong>
                                            <div style="font-size: 0.82rem; color: #64748B;"><?php echo esc_html($nt_venue); ?></div>
                                        </td>
                                        <td style="padding: 1rem;">
                                            <strong><?php echo esc_html($nt_date ?: 'TBA'); ?></strong>
                                            <div style="font-size: 0.8rem; color: #64748B;"><?php echo esc_html($nt_time); ?></div>
                                        </td>
                                        <td style="padding: 1rem;">
                                            <span style="background: #ECFDF5; color: #047857; border: 1px solid #A7F3D0; padding: 3px 10px; border-radius: 999px; font-size: 0.75rem; font-weight: 800;">
                                                FREE ENTRY – NO TICKET REQUIRED
                                            </span>
                                        </td>
                                        <td style="padding: 1rem;">
                                            <?php if ($nt_ev->post_status === 'publish') : ?>
                                                <span style="background: rgba(16,185,129,0.12); color: #047857; padding: 3px 10px; border-radius: 999px; font-size: 0.78rem; font-weight: 700;">● Published</span>
                                            <?php else : ?>
                                                <span style="background: #F1F5F9; color: #64748B; padding: 3px 10px; border-radius: 999px; font-size: 0.78rem; font-weight: 700;">Draft</span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="padding: 1rem; text-align: right;">
                                            <div style="display: inline-flex; gap: 0.45rem; flex-wrap: wrap; justify-content: flex-end;">
                                                <a href="<?php echo esc_url(get_permalink($nt_id)); ?>" target="_blank" class="ep-btn ep-btn-sm ep-btn-outline" style="font-size: 0.78rem;">View</a>
                                                <button type="button" class="ep-btn ep-btn-sm" style="background: #EFF6FF; color: #1D4ED8; border: 1px solid #BFDBFE; font-weight: 700; font-size: 0.78rem;" onclick='openAdminNonTicketedModal(<?php echo wp_json_encode($nt_edit_payload); ?>)'>
                                                    Edit
                                                </button>
                                                <form method="POST" style="margin: 0;">
                                                    <?php wp_nonce_field('ep_admin_action', 'ep_admin_nonce'); ?>
                                                    <input type="hidden" name="ep_admin_action" value="toggle_non_ticketed_status">
                                                    <input type="hidden" name="event_id" value="<?php echo esc_attr($nt_id); ?>">
                                                    <button type="submit" class="ep-btn ep-btn-sm" style="background: #FFFBEB; color: #92400E; border: 1px solid #FDE68A; font-weight: 700; font-size: 0.78rem;">
                                                        <?php echo ($nt_ev->post_status === 'publish') ? 'Unpublish' : 'Publish'; ?>
                                                    </button>
                                                </form>
                                                <form method="POST" style="margin: 0;">
                                                    <?php wp_nonce_field('ep_admin_action', 'ep_admin_nonce'); ?>
                                                    <input type="hidden" name="ep_admin_action" value="delete_non_ticketed_event">
                                                    <input type="hidden" name="event_id" value="<?php echo esc_attr($nt_id); ?>">
                                                    <button type="button" class="ep-btn ep-btn-sm" style="background: rgba(239,68,68,0.1); color: #DC2626; border: 1px solid rgba(239,68,68,0.3); font-weight: 700; font-size: 0.78rem;" onclick="openAdminConfirmModal(this.form, {
                                                        title: 'Delete Free Public Event',
                                                        message: 'Move \'<?php echo esc_js($nt_ev->post_title); ?>\' to trash? It will immediately be removed from public listings.',
                                                        confirmText: 'Delete Event',
                                                        type: 'danger',
                                                        icon: '🗑️'
                                                    });">
                                                        Delete
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- 1C. Towns & Locations Management (Under Event Management) -->
        <div id="towns-management" style="background: #fff; border: 1px solid var(--ep-slate-200); border-radius: 16px; overflow: hidden; box-shadow: var(--ep-shadow-sm); margin-bottom: 2.5rem;">
            <div style="padding: 1.5rem 2rem; background: #0F172A; color: #fff; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
                <div>
                    <h2 style="font-size: 1.3rem; font-weight: 800; margin: 0 0 0.25rem 0;">Towns &amp; Locations (<?php echo count($all_towns); ?>)</h2>
                    <p style="color: #94A3B8; font-size: 0.88rem; margin: 0;">Manage Namibian towns, approve organiser submissions, and control public location filters.</p>
                </div>
                <div style="display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap;">
                    <?php if ($pending_towns_count > 0) : ?>
                        <span style="background: rgba(245,158,11,0.22); color: #FCD34D; padding: 4px 12px; border-radius: 20px; font-size: 0.82rem; font-weight: 800;">
                            <?php echo intval($pending_towns_count); ?> Pending Approval
                        </span>
                    <?php endif; ?>
                    <span style="background: rgba(0,180,216,0.2); color: #38BDF8; padding: 4px 12px; border-radius: 20px; font-size: 0.82rem; font-weight: 800;">
                        Dynamic Taxonomy
                    </span>
                </div>
            </div>

            <div style="padding: 1.5rem 2rem;">
                <!-- Add New Town + Search & Status Filter Bar -->
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 1.25rem; margin-bottom: 1.5rem; align-items: end;">
                    <form method="POST" style="display: flex; gap: 0.65rem; flex-wrap: wrap; align-items: end; background: #F8FAFC; border: 1px solid var(--ep-slate-200); border-radius: 12px; padding: 0.9rem 1rem;">
                        <?php wp_nonce_field('ep_admin_action', 'ep_admin_nonce'); ?>
                        <input type="hidden" name="ep_admin_action" value="add_town">
                        <div style="flex: 1.3; min-width: 140px;">
                            <label style="display: block; font-size: 0.72rem; font-weight: 800; color: #475569; text-transform: uppercase; margin-bottom: 0.3rem;">Town Name *</label>
                            <input type="text" name="town_name" required placeholder="e.g. Ondangwa" style="width: 100%; padding: 0.55rem 0.75rem; border: 1px solid #CBD5E1; border-radius: 8px; font-size: 0.88rem;">
                        </div>
                        <div style="flex: 1; min-width: 120px;">
                            <label style="display: block; font-size: 0.72rem; font-weight: 800; color: #475569; text-transform: uppercase; margin-bottom: 0.3rem;">Region</label>
                            <input type="text" name="town_region" placeholder="e.g. Oshana" style="width: 100%; padding: 0.55rem 0.75rem; border: 1px solid #CBD5E1; border-radius: 8px; font-size: 0.88rem;">
                        </div>
                        <button type="submit" class="ep-btn ep-btn-primary ep-btn-sm" style="height: 38px;">+ Add Town</button>
                    </form>

                    <div style="display: flex; gap: 0.65rem; flex-wrap: wrap; align-items: end; background: #F8FAFC; border: 1px solid var(--ep-slate-200); border-radius: 12px; padding: 0.9rem 1rem;">
                        <div style="flex: 1.4; min-width: 150px;">
                            <label style="display: block; font-size: 0.72rem; font-weight: 800; color: #475569; text-transform: uppercase; margin-bottom: 0.3rem;">Search Towns</label>
                            <input type="text" id="epAdminTownSearch" oninput="filterAdminTowns()" placeholder="Filter by town or region..." style="width: 100%; padding: 0.55rem 0.75rem; border: 1px solid #CBD5E1; border-radius: 8px; font-size: 0.88rem;">
                        </div>
                        <div style="flex: 1; min-width: 130px;">
                            <label style="display: block; font-size: 0.72rem; font-weight: 800; color: #475569; text-transform: uppercase; margin-bottom: 0.3rem;">Status</label>
                            <select id="epAdminTownStatusFilter" onchange="filterAdminTowns()" style="width: 100%; padding: 0.55rem 0.75rem; border: 1px solid #CBD5E1; border-radius: 8px; font-size: 0.88rem; background: #fff;">
                                <option value="">All Statuses</option>
                                <option value="pending">Pending Approval</option>
                                <option value="approved">Approved</option>
                                <option value="rejected">Rejected</option>
                                <option value="inactive">Inactive</option>
                            </select>
                        </div>
                    </div>
                </div>

                <?php if (empty($all_towns)) : ?>
                    <p style="color: #64748B; text-align: center; padding: 2rem;">No towns configured yet.</p>
                <?php else : ?>
                    <div style="overflow-x: auto; max-height: 460px; overflow-y: auto;">
                        <table style="width: 100%; border-collapse: collapse; font-size: 0.9rem; text-align: left;">
                            <thead style="position: sticky; top: 0; background: #fff; z-index: 2;">
                                <tr style="border-bottom: 2px solid var(--ep-slate-200); color: #64748B; font-size: 0.78rem; text-transform: uppercase;">
                                    <th style="padding: 0.75rem;">Town &amp; Region</th>
                                    <th style="padding: 0.75rem;">Status</th>
                                    <th style="padding: 0.75rem;">Submitted By</th>
                                    <th style="padding: 0.75rem;">Events</th>
                                    <th style="padding: 0.75rem; text-align: right;">Actions</th>
                                </tr>
                            </thead>
                            <tbody id="epAdminTownsBody">
                                <?php foreach ($all_towns as $town) :
                                    $t_status = $town->status;
                                    $badge_style = 'background: #ECFDF5; color: #065F46;';
                                    if ($t_status === TownStatus::PENDING) {
                                        $badge_style = 'background: #FFFBEB; color: #92400E;';
                                    } elseif ($t_status === TownStatus::REJECTED) {
                                        $badge_style = 'background: #FEF2F2; color: #991B1B;';
                                    } elseif ($t_status === TownStatus::INACTIVE) {
                                        $badge_style = 'background: #F1F5F9; color: #475569;';
                                    }
                                ?>
                                    <tr class="ep-admin-town-row" data-search="<?php echo esc_attr(strtolower($town->name . ' ' . $town->region . ' ' . $town->slug)); ?>" data-status="<?php echo esc_attr($t_status); ?>" style="border-bottom: 1px solid var(--ep-slate-100);">
                                        <td style="padding: 0.85rem 0.75rem;">
                                            <strong style="color: var(--ep-navy);"><?php echo esc_html($town->name); ?></strong>
                                            <?php if (!empty($town->region)) : ?>
                                                <span style="color: #64748B; font-size: 0.84rem;">(<?php echo esc_html($town->region); ?>)</span>
                                            <?php endif; ?>
                                            <div style="font-size: 0.74rem; color: #94A3B8;"><code><?php echo esc_html($town->slug); ?></code></div>
                                        </td>
                                        <td style="padding: 0.85rem 0.75rem;">
                                            <span style="padding: 3px 9px; border-radius: 999px; font-weight: 700; font-size: 0.75rem; <?php echo esc_attr($badge_style); ?>">
                                                <?php echo esc_html($town->status_label); ?>
                                            </span>
                                        </td>
                                        <td style="padding: 0.85rem 0.75rem; color: #475569; font-size: 0.84rem;">
                                            <?php echo esc_html($town->submitted_by_name); ?>
                                        </td>
                                        <td style="padding: 0.85rem 0.75rem; font-weight: 800; color: var(--ep-navy);">
                                            <?php echo intval($town->count); ?>
                                        </td>
                                        <td style="padding: 0.85rem 0.75rem; text-align: right;">
                                            <div style="display: inline-flex; gap: 0.4rem; flex-wrap: wrap; justify-content: flex-end;">
                                                <?php if ($t_status === TownStatus::PENDING) : ?>
                                                    <form method="POST" style="margin: 0;">
                                                        <?php wp_nonce_field('ep_admin_action', 'ep_admin_nonce'); ?>
                                                        <input type="hidden" name="ep_admin_action" value="approve_town">
                                                        <input type="hidden" name="town_term_id" value="<?php echo intval($town->term_id); ?>">
                                                        <button type="submit" class="ep-btn ep-btn-primary ep-btn-sm" style="background: #059669; border-color: #059669; font-size: 0.76rem;">✓ Approve</button>
                                                    </form>
                                                    <form method="POST" style="margin: 0;">
                                                        <?php wp_nonce_field('ep_admin_action', 'ep_admin_nonce'); ?>
                                                        <input type="hidden" name="ep_admin_action" value="reject_town">
                                                        <input type="hidden" name="town_term_id" value="<?php echo intval($town->term_id); ?>">
                                                        <button type="submit" class="ep-btn ep-btn-outline ep-btn-sm" style="color: #DC2626; border-color: #FECACA; font-size: 0.76rem;">Reject</button>
                                                    </form>
                                                <?php endif; ?>

                                                <button type="button" onclick="openAdminEditTownModal(<?php echo intval($town->term_id); ?>, '<?php echo esc_js($town->name); ?>', '<?php echo esc_js($town->region); ?>')" class="ep-btn ep-btn-outline ep-btn-sm" style="font-size: 0.76rem;">Edit</button>

                                                <?php if ($t_status === TownStatus::APPROVED || $t_status === TownStatus::INACTIVE) : ?>
                                                    <form method="POST" style="margin: 0;">
                                                        <?php wp_nonce_field('ep_admin_action', 'ep_admin_nonce'); ?>
                                                        <input type="hidden" name="ep_admin_action" value="toggle_town_active">
                                                        <input type="hidden" name="town_term_id" value="<?php echo intval($town->term_id); ?>">
                                                        <button type="submit" class="ep-btn ep-btn-outline ep-btn-sm" style="font-size: 0.76rem;">
                                                            <?php echo $t_status === TownStatus::INACTIVE ? 'Activate' : 'Deactivate'; ?>
                                                        </button>
                                                    </form>
                                                <?php endif; ?>

                                                <form method="POST" style="margin: 0;">
                                                    <?php wp_nonce_field('ep_admin_action', 'ep_admin_nonce'); ?>
                                                    <input type="hidden" name="ep_admin_action" value="delete_town">
                                                    <input type="hidden" name="town_term_id" value="<?php echo intval($town->term_id); ?>">
                                                    <button type="button" onclick="openAdminConfirmModal(this.closest('form'), { title: 'Delete Town', message: 'Delete town <strong><?php echo esc_js($town->name); ?></strong>? Existing events (<?php echo intval($town->count); ?>) will safely keep their location label.', confirmText: 'Delete Town', icon: '🗑️', theme: 'danger' })" class="ep-btn ep-btn-outline ep-btn-sm" style="color: #DC2626; border-color: #FECACA; font-size: 0.76rem;">Delete</button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- 2. Organiser Application Vetting Queue -->
        <div style="background: #fff; border: 1px solid var(--ep-slate-200); border-radius: 16px; overflow: hidden; box-shadow: var(--ep-shadow-sm);">
            <div style="padding: 1.5rem 2rem; background: var(--ep-navy); color: #fff; display: flex; justify-content: space-between; align-items: center;">
                <div>
                    <h2 style="font-size: 1.3rem; font-weight: 800; margin: 0 0 0.25rem 0;">Organiser Accreditation Queue (<?php echo count($pending_organisers); ?>)</h2>
                    <p style="color: #94A3B8; font-size: 0.88rem; margin: 0;">Review event promoter onboarding submissions and grant publishing rights.</p>
                </div>
                <span style="background: rgba(0,229,255,0.15); color: var(--ep-cyan); padding: 4px 12px; border-radius: 20px; font-size: 0.82rem; font-weight: 800;">
                    <?php echo count($pending_organisers); ?> Pending Accreditation
                </span>
            </div>

            <div style="padding: 1.5rem 2rem;">
                <?php if (empty($pending_organisers)) : ?>
                    <div style="text-align: center; padding: 3rem 1rem; color: #64748B;">
                        <span style="font-size: 2.5rem; display: block; margin-bottom: 0.75rem;">💼</span>
                        <h4 style="font-size: 1.15rem; font-weight: 800; color: var(--ep-navy); margin-bottom: 0.25rem;">All Organiser Applications Reviewed</h4>
                        <p style="margin: 0; font-size: 0.92rem;">No new promoter applications currently require compliance verification.</p>
                    </div>
                <?php else : ?>
                    <div style="overflow-x: auto;">
                        <table style="width: 100%; border-collapse: collapse; font-size: 0.92rem; text-align: left;">
                            <thead>
                                <tr style="border-bottom: 2px solid var(--ep-slate-200); color: #64748B; font-size: 0.8rem; text-transform: uppercase;">
                                    <th style="padding: 0.75rem 1rem;">Company / Brand</th>
                                    <th style="padding: 0.75rem 1rem;">Contact Person</th>
                                    <th style="padding: 0.75rem 1rem;">Region & Category</th>
                                    <th style="padding: 0.75rem 1rem;">Banking Entity</th>
                                    <th style="padding: 0.75rem 1rem; text-align: right;">Accreditation Decision</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($pending_organisers as $porg) :
                                    $org_name  = get_post_meta($porg->ID, '_ep_org_name', true) ?: $porg->post_title;
                                    $contact   = get_post_meta($porg->ID, '_ep_org_contact', true);
                                    $email     = get_post_meta($porg->ID, '_ep_org_email', true);
                                    $phone     = get_post_meta($porg->ID, '_ep_org_phone', true);
                                    $town      = get_post_meta($porg->ID, '_ep_org_town', true) ?: 'Windhoek';
                                    $cat       = get_post_meta($porg->ID, '_ep_org_category', true) ?: 'Entertainment';
                                    $bank      = get_post_meta($porg->ID, '_ep_org_bank', true) ?: 'Bank Windhoek';
                                ?>
                                    <tr style="border-bottom: 1px solid var(--ep-slate-200);">
                                        <td style="padding: 1rem;">
                                            <strong style="color: var(--ep-navy); font-size: 1rem;"><?php echo esc_html($org_name); ?></strong>
                                            <div style="font-size: 0.8rem; color: #64748B;">Registered: <?php echo esc_html(get_the_date('j M Y, H:i', $porg->ID)); ?></div>
                                        </td>
                                        <td style="padding: 1rem;">
                                            <div><?php echo esc_html($contact); ?></div>
                                            <div style="font-size: 0.8rem; color: #64748B;"><?php echo esc_html($email); ?> &bull; <?php echo esc_html($phone); ?></div>
                                            <?php 
                                            $is_org_email_v = get_post_meta($porg->ID, '_ep_org_email_verified', true) == '1';
                                            if ($is_org_email_v) : ?>
                                                <span style="display:inline-block; margin-top:4px; background:rgba(16,185,129,0.1); color:#059669; font-size:0.75rem; font-weight:700; padding:1px 6px; border-radius:4px;">Email Verified ✓</span>
                                            <?php else : ?>
                                                <span style="display:inline-block; margin-top:4px; background:rgba(245,158,11,0.12); color:#B45309; font-size:0.75rem; font-weight:700; padding:1px 6px; border-radius:4px;">Email Verification Pending ⏳</span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="padding: 1rem;">
                                            <div>📍 <?php echo esc_html(ucfirst($town)); ?></div>
                                            <div style="font-size: 0.8rem; color: var(--ep-teal-dark); font-weight: 700;"><?php echo esc_html($cat); ?></div>
                                        </td>
                                        <td style="padding: 1rem;">
                                            🏦 <?php echo esc_html($bank); ?>
                                        </td>
                                        <td style="padding: 1rem; text-align: right;">
                                            <div style="display: flex; gap: 0.5rem; justify-content: flex-end;">
                                                <form method="POST" action="" style="display: inline;">
                                                    <?php wp_nonce_field('ep_admin_action', 'ep_admin_nonce'); ?>
                                                    <input type="hidden" name="ep_admin_action" value="approve_organiser">
                                                    <input type="hidden" name="app_id" value="<?php echo esc_attr($porg->ID); ?>">
                                                    <button type="button" class="ep-btn ep-btn-sm" style="background: #10B981; color: #fff; font-weight: 700;" onclick="openAdminConfirmModal(this.form, {
                                                        title: 'Accredit Organiser',
                                                        message: 'Are you sure you want to accredit <strong><?php echo esc_js($org_name); ?></strong> and grant live event publishing privileges on EventPass Namibia?',
                                                        confirmText: '✓ Yes, Accredit Organiser',
                                                        theme: 'success',
                                                        icon: '✓'
                                                    });">
                                                        ✓ Accredit Organiser
                                                    </button>
                                                </form>
                                                <form method="POST" action="" style="display: inline;">
                                                    <?php wp_nonce_field('ep_admin_action', 'ep_admin_nonce'); ?>
                                                    <input type="hidden" name="ep_admin_action" value="reject_organiser">
                                                    <input type="hidden" name="app_id" value="<?php echo esc_attr($porg->ID); ?>">
                                                    <button type="button" class="ep-btn ep-btn-sm" style="background: rgba(239,68,68,0.1); color: #DC2626; border: 1px solid rgba(239,68,68,0.3); font-weight: 700;" onclick="openAdminConfirmModal(this.form, {
                                                        title: 'Decline Organiser Application',
                                                        message: 'Are you sure you want to decline the accreditation application for <strong><?php echo esc_js($org_name); ?></strong>?',
                                                        confirmText: 'Yes, Decline Application',
                                                        theme: 'danger',
                                                        icon: '⚠️'
                                                    });">
                                                        Decline
                                                    </button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- 2B. Pending Instant EFT Payment Verification Queue -->
        <div id="eft-verification" style="background: #fff; border: 1px solid var(--ep-slate-200); border-radius: 16px; overflow: hidden; box-shadow: var(--ep-shadow-sm); margin-bottom: 2.5rem;">
            <div style="padding: 1.5rem 2rem; background: #1E3A8A; color: #fff; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
                <div>
                    <h2 style="font-size: 1.3rem; font-weight: 800; margin: 0 0 0.25rem 0;">Pending Instant EFT Payments (<?php echo count($pending_eft_orders); ?>)</h2>
                    <p style="color: #BFDBFE; font-size: 0.88rem; margin: 0;">Verify customer EFT deposits against Nedbank Namibia (<?php echo esc_html($eft_bank_cfg['account_number'] ?? '11990742288'); ?>) to automatically issue QR-coded tickets.</p>
                </div>
                <span style="background: rgba(251,191,36,0.25); color: #FDE68A; padding: 4px 12px; border-radius: 20px; font-size: 0.82rem; font-weight: 800;">
                    <?php echo count($pending_eft_orders); ?> Awaiting Verification
                </span>
            </div>

            <div style="padding: 1.5rem 2rem;">
                <?php if (empty($pending_eft_orders)) : ?>
                    <div style="text-align: center; padding: 2.5rem 1rem; color: #64748B;">
                        <span style="font-size: 2.25rem; display: block; margin-bottom: 0.5rem;">🏦</span>
                        <h4 style="font-size: 1.1rem; font-weight: 800; color: var(--ep-navy); margin-bottom: 0.25rem;">No Pending EFT Bookings</h4>
                        <p style="margin: 0; font-size: 0.9rem;">All customer Instant EFT bookings have been verified and settled.</p>
                    </div>
                <?php else : ?>
                    <div style="overflow-x: auto;">
                        <table style="width: 100%; border-collapse: collapse; font-size: 0.9rem; text-align: left;">
                            <thead>
                                <tr style="border-bottom: 2px solid var(--ep-slate-200); color: #64748B; font-size: 0.78rem; text-transform: uppercase;">
                                    <th style="padding: 0.75rem 0.75rem;">Booking Ref</th>
                                    <th style="padding: 0.75rem 0.75rem;">Customer</th>
                                    <th style="padding: 0.75rem 0.75rem;">Event</th>
                                    <th style="padding: 0.75rem 0.75rem;">Amount Due</th>
                                    <th style="padding: 0.75rem 0.75rem;">Customer EFT Ref</th>
                                    <th style="padding: 0.75rem 0.75rem; text-align: right;">Verification Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($pending_eft_orders as $pe) :
                                    $pe_id     = $pe->ID;
                                    $pe_num    = get_post_meta($pe_id, '_ep_order_number', true) ?: ('EP-' . $pe_id);
                                    $pe_cname  = get_post_meta($pe_id, '_ep_order_customer_name', true) ?: 'Attendee';
                                    $pe_cemail = get_post_meta($pe_id, '_ep_order_customer_email', true);
                                    $pe_cphone = get_post_meta($pe_id, '_ep_order_customer_phone', true);
                                    $pe_ev_id  = intval(get_post_meta($pe_id, '_ep_order_event_id', true));
                                    $pe_ev     = $pe_ev_id ? get_the_title($pe_ev_id) : 'Event';
                                    $pe_total  = floatval(get_post_meta($pe_id, '_ep_order_total', true));
                                    $pe_cref   = get_post_meta($pe_id, '_ep_eft_customer_ref', true);
                                    $pe_cnote  = get_post_meta($pe_id, '_ep_eft_customer_note', true);
                                ?>
                                    <tr style="border-bottom: 1px solid var(--ep-slate-100);">
                                        <td style="padding: 0.9rem 0.75rem;">
                                            <code style="font-weight: 800; color: #0284C7;"><?php echo esc_html($pe_num); ?></code>
                                            <div style="font-size: 0.75rem; color: #64748B; margin-top: 2px;"><?php echo esc_html(get_the_date('M j, H:i', $pe_id)); ?></div>
                                        </td>
                                        <td style="padding: 0.9rem 0.75rem;">
                                            <strong style="color: var(--ep-navy); display: block;"><?php echo esc_html($pe_cname); ?></strong>
                                            <span style="font-size: 0.78rem; color: #64748B;"><?php echo esc_html($pe_cemail); ?><?php echo $pe_cphone ? ' • ' . esc_html($pe_cphone) : ''; ?></span>
                                        </td>
                                        <td style="padding: 0.9rem 0.75rem; font-weight: 600; color: var(--ep-navy);"><?php echo esc_html($pe_ev); ?></td>
                                        <td style="padding: 0.9rem 0.75rem; font-weight: 900; color: #047857;">N$ <?php echo number_format($pe_total, 2); ?></td>
                                        <td style="padding: 0.9rem 0.75rem;">
                                            <?php if (!empty($pe_cref)) : ?>
                                                <code style="background: #ECFDF5; color: #065F46; padding: 3px 7px; border-radius: 4px; font-weight: 700;"><?php echo esc_html($pe_cref); ?></code>
                                                <?php if (!empty($pe_cnote)) : ?>
                                                    <div style="font-size: 0.75rem; color: #64748B; margin-top: 2px;"><?php echo esc_html($pe_cnote); ?></div>
                                                <?php endif; ?>
                                            <?php else : ?>
                                                <span style="font-size: 0.78rem; color: #94A3B8; font-style: italic;">Via <?php echo esc_html($eft_bank_cfg['proof_email'] ?? 'sales@eventpass.com.na'); ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="padding: 0.9rem 0.75rem; text-align: right;">
                                            <div style="display: inline-flex; gap: 0.45rem; align-items: center; flex-wrap: wrap; justify-content: flex-end;">
                                                <form method="POST" style="display: inline-flex; gap: 0.4rem; align-items: center;">
                                                    <?php wp_nonce_field('ep_admin_action', 'ep_admin_nonce'); ?>
                                                    <input type="hidden" name="ep_admin_action" value="confirm_eft_payment">
                                                    <input type="hidden" name="order_id" value="<?php echo intval($pe_id); ?>">
                                                    <input type="text" name="admin_eft_ref" maxlength="30" pattern="[A-Z0-9]{4,30}" title="Uppercase letters (A-Z) and numbers (0-9) only" oninput="this.value = this.value.toUpperCase().replace(/[^A-Z0-9]/g, '');" placeholder="Bank Stmt Ref (opt)" style="width: 130px; padding: 0.35rem 0.55rem; border: 1px solid #CBD5E1; border-radius: 6px; font-size: 0.78rem; text-transform: uppercase;">
                                                    <button type="button" onclick="openAdminConfirmModal(this.closest('form'), { title: 'Confirm EFT Payment', message: 'Confirm EFT payment received for <strong><?php echo esc_js($pe_num); ?></strong> (N$ <?php echo esc_js(number_format($pe_total, 2)); ?>) and automatically issue QR tickets?', confirmText: 'Confirm &amp; Issue Tickets', icon: '🏦', theme: 'success' })" class="ep-btn ep-btn-primary ep-btn-sm" style="background: #059669; border-color: #059669;">✓ Confirm &amp; Issue</button>
                                                </form>
                                                <form method="POST" style="display: inline;">
                                                    <?php wp_nonce_field('ep_admin_action', 'ep_admin_nonce'); ?>
                                                    <input type="hidden" name="ep_admin_action" value="cancel_eft_payment">
                                                    <input type="hidden" name="order_id" value="<?php echo intval($pe_id); ?>">
                                                    <button type="button" onclick="openAdminConfirmModal(this.closest('form'), { title: 'Cancel Pending EFT Booking', message: 'Cancel pending booking <strong><?php echo esc_js($pe_num); ?></strong> and release reserved tickets back to inventory?', confirmText: 'Cancel Booking', icon: '⚠️', theme: 'danger' })" class="ep-btn ep-btn-outline ep-btn-sm" style="color: #DC2626; border-color: #FECACA;">Cancel</button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

                <!-- Official EFT Bank Details Summary -->
                <details style="margin-top: 1.5rem; border: 1px solid var(--ep-slate-200); border-radius: 10px; padding: 0.85rem 1.15rem; background: #F8FAFC;">
                    <summary style="cursor: pointer; font-weight: 800; color: var(--ep-navy); font-size: 0.9rem;">🏦 Official EFT Bank Account Settings (<?php echo esc_html(($eft_bank_cfg['bank_name'] ?? 'Nedbank Namibia Limited') . ' • ' . ($eft_bank_cfg['account_number'] ?? '11990742288')); ?>)</summary>
                    <form method="POST" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 0.75rem; margin-top: 1rem;">
                        <?php wp_nonce_field('ep_admin_action', 'ep_admin_nonce'); ?>
                        <input type="hidden" name="ep_admin_action" value="save_eft_bank_details">
                        <div><label style="font-size: 0.75rem; font-weight: 700; color: #475569;">Bank Name</label><input type="text" name="eft_bank_name" value="<?php echo esc_attr($eft_bank_cfg['bank_name'] ?? ''); ?>" style="width: 100%; padding: 0.45rem 0.65rem; border: 1px solid #CBD5E1; border-radius: 6px; font-size: 0.84rem;"></div>
                        <div><label style="font-size: 0.75rem; font-weight: 700; color: #475569;">Account Name</label><input type="text" name="eft_account_name" value="<?php echo esc_attr($eft_bank_cfg['account_name'] ?? ''); ?>" style="width: 100%; padding: 0.45rem 0.65rem; border: 1px solid #CBD5E1; border-radius: 6px; font-size: 0.84rem;"></div>
                        <div><label style="font-size: 0.75rem; font-weight: 700; color: #475569;">Account Type</label><input type="text" name="eft_account_type" value="<?php echo esc_attr($eft_bank_cfg['account_type'] ?? ''); ?>" style="width: 100%; padding: 0.45rem 0.65rem; border: 1px solid #CBD5E1; border-radius: 6px; font-size: 0.84rem;"></div>
                        <div><label style="font-size: 0.75rem; font-weight: 700; color: #475569;">Account Number</label><input type="text" name="eft_account_number" value="<?php echo esc_attr($eft_bank_cfg['account_number'] ?? ''); ?>" style="width: 100%; padding: 0.45rem 0.65rem; border: 1px solid #CBD5E1; border-radius: 6px; font-size: 0.84rem;"></div>
                        <div><label style="font-size: 0.75rem; font-weight: 700; color: #475569;">Branch</label><input type="text" name="eft_branch_name" value="<?php echo esc_attr($eft_bank_cfg['branch_name'] ?? ''); ?>" style="width: 100%; padding: 0.45rem 0.65rem; border: 1px solid #CBD5E1; border-radius: 6px; font-size: 0.84rem;"></div>
                        <div><label style="font-size: 0.75rem; font-weight: 700; color: #475569;">Branch Code</label><input type="text" name="eft_branch_code" value="<?php echo esc_attr($eft_bank_cfg['branch_code'] ?? ''); ?>" style="width: 100%; padding: 0.45rem 0.65rem; border: 1px solid #CBD5E1; border-radius: 6px; font-size: 0.84rem;"></div>
                        <div><label style="font-size: 0.75rem; font-weight: 700; color: #475569;">SWIFT Code</label><input type="text" name="eft_swift_code" value="<?php echo esc_attr($eft_bank_cfg['swift_code'] ?? ''); ?>" style="width: 100%; padding: 0.45rem 0.65rem; border: 1px solid #CBD5E1; border-radius: 6px; font-size: 0.84rem;"></div>
                        <div><label style="font-size: 0.75rem; font-weight: 700; color: #475569;">Proof of Payment Email</label><input type="email" name="eft_proof_email" value="<?php echo esc_attr($eft_bank_cfg['proof_email'] ?? ''); ?>" style="width: 100%; padding: 0.45rem 0.65rem; border: 1px solid #CBD5E1; border-radius: 6px; font-size: 0.84rem;"></div>
                        <div style="grid-column: 1 / -1; text-align: right;"><button type="submit" class="ep-btn ep-btn-secondary ep-btn-sm">Save Bank Details</button></div>
                    </form>
                </details>
                <!-- Brevo SMTP Diagnostic Test -->
                <details style="margin-top: 0.85rem; border: 1px solid var(--ep-slate-200); border-radius: 10px; padding: 0.85rem 1.15rem; background: #F8FAFC;">
                    <summary style="cursor: pointer; font-weight: 800; color: var(--ep-navy); font-size: 0.9rem;">📧 Email &amp; SMTP Diagnostic Test</summary>
                    <form method="POST" style="display: flex; gap: 0.65rem; flex-wrap: wrap; align-items: center; margin-top: 0.9rem;">
                        <?php wp_nonce_field('ep_admin_action', 'ep_admin_nonce'); ?>
                        <input type="hidden" name="ep_admin_action" value="test_brevo_smtp">
                        <input type="email" name="test_email" required placeholder="Enter recipient email (e.g. your@gmail.com)" style="flex: 1; min-width: 240px; padding: 0.5rem 0.75rem; border: 1px solid #CBD5E1; border-radius: 8px; font-size: 0.88rem;">
                        <button type="submit" class="ep-btn ep-btn-primary ep-btn-sm">Send Test Email</button>
                    </form>
                </details>
            </div>
        </div>

        <!-- 3. Payout Settlement & Banking Remittance -->
        <div style="background: #fff; border: 1px solid var(--ep-slate-200); border-radius: 16px; overflow: hidden; box-shadow: var(--ep-shadow-sm);">
            <div style="padding: 1.5rem 2rem; background: #064E3B; color: #fff; display: flex; justify-content: space-between; align-items: center;">
                <div>
                    <h2 style="font-size: 1.3rem; font-weight: 800; margin: 0 0 0.25rem 0;">Payout Settlement & Remittance Desk (<?php echo count($pending_payouts); ?>)</h2>
                    <p style="color: #A7F3D0; font-size: 0.88rem; margin: 0;">Disburse net ticket proceeds to Namibian commercial bank accounts via Electronic Funds Transfer.</p>
                </div>
                <span style="background: rgba(16,185,129,0.25); color: #34D399; padding: 4px 12px; border-radius: 20px; font-size: 0.82rem; font-weight: 800;">
                    <?php echo count($pending_payouts); ?> Pending Remittance
                </span>
            </div>

            <div style="padding: 1.5rem 2rem;">
                <?php if (empty($pending_payouts)) : ?>
                    <div style="text-align: center; padding: 3rem 1rem; color: #64748B;">
                        <span style="font-size: 2.5rem; display: block; margin-bottom: 0.75rem;">💰</span>
                        <h4 style="font-size: 1.15rem; font-weight: 800; color: var(--ep-navy); margin-bottom: 0.25rem;">All Payout Settlements Up to Date</h4>
                        <p style="margin: 0; font-size: 0.92rem;">No outstanding organiser withdrawal requests awaiting commercial bank remittance.</p>
                    </div>
                <?php else : ?>
                    <div style="overflow-x: auto;">
                        <table style="width: 100%; border-collapse: collapse; font-size: 0.92rem; text-align: left;">
                            <thead>
                                <tr style="border-bottom: 2px solid var(--ep-slate-200); color: #64748B; font-size: 0.8rem; text-transform: uppercase;">
                                    <th style="padding: 0.75rem 1rem;">Payout Reference</th>
                                    <th style="padding: 0.75rem 1rem;">Beneficiary Organiser</th>
                                    <th style="padding: 0.75rem 1rem;">Banking Destination</th>
                                    <th style="padding: 0.75rem 1rem;">Settlement Amount</th>
                                    <th style="padding: 0.75rem 1rem; text-align: right;">EFT Disbursement</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($pending_payouts as $pay) :
                                    $p_ref     = get_post_meta($pay->ID, '_ep_payout_reference', true) ?: 'PAY-' . $pay->ID;
                                    $p_name    = get_post_meta($pay->ID, '_ep_payout_organiser_name', true) ?: 'Promoter';
                                    $p_email   = get_post_meta($pay->ID, '_ep_payout_organiser_email', true);
                                    $p_bank    = get_post_meta($pay->ID, '_ep_payout_bank_name', true) ?: 'Bank Windhoek';
                                    $p_acc     = get_post_meta($pay->ID, '_ep_payout_account_number', true) ?: '0000000000';
                                    $p_branch  = get_post_meta($pay->ID, '_ep_payout_branch_code', true) ?: '481972';
                                    $p_amount  = floatval(get_post_meta($pay->ID, '_ep_payout_amount', true));
                                ?>
                                    <tr style="border-bottom: 1px solid var(--ep-slate-200);">
                                        <td style="padding: 1rem;">
                                            <code style="font-weight: 800; color: #00B4D8; font-size: 0.95rem;"><?php echo esc_html($p_ref); ?></code>
                                            <div style="font-size: 0.8rem; color: #64748B;">Requested: <?php echo esc_html(get_the_date('j M Y, H:i', $pay->ID)); ?></div>
                                        </td>
                                        <td style="padding: 1rem;">
                                            <strong><?php echo esc_html($p_name); ?></strong>
                                            <div style="font-size: 0.8rem; color: #64748B;"><?php echo esc_html($p_email); ?></div>
                                        </td>
                                        <td style="padding: 1rem;">
                                            <div style="font-weight: 700; color: var(--ep-navy);">🏦 <?php echo esc_html($p_bank); ?></div>
                                            <div style="font-size: 0.82rem; color: #64748B;">Acc: <code><?php echo esc_html($p_acc); ?></code> &bull; Branch: <?php echo esc_html($p_branch); ?></div>
                                        </td>
                                        <td style="padding: 1rem;">
                                            <span style="font-size: 1.15rem; font-weight: 900; color: #047857;">
                                                N$ <?php echo number_format($p_amount, 2); ?>
                                            </span>
                                        </td>
                                        <td style="padding: 1rem; text-align: right;">
                                            <form method="POST" action="" style="display: flex; gap: 0.5rem; justify-content: flex-end; align-items: center;">
                                                <?php wp_nonce_field('ep_admin_action', 'ep_admin_nonce'); ?>
                                                <input type="hidden" name="ep_admin_action" value="process_payout">
                                                <input type="hidden" name="payout_id" value="<?php echo esc_attr($pay->ID); ?>">
                                                <input type="text" name="eft_reference" placeholder="EFT Trace Ref" required style="padding: 0.4rem 0.6rem; border: 1px solid var(--ep-slate-200); border-radius: 6px; font-size: 0.82rem; width: 140px;">
                                                <button type="button" class="ep-btn ep-btn-sm" style="background: #10B981; color: #fff; font-weight: 700; white-space: nowrap;" onclick="const refInput = this.form.querySelector('input[name=eft_reference]'); const ref = refInput ? refInput.value.trim() : ''; if (!ref) { if (refInput) refInput.focus(); alert('Please enter an EFT Trace Reference first.'); return; } openAdminConfirmModal(this.form, {
                                                    title: 'Confirm EFT Remittance',
                                                    message: 'Remit net proceeds of <strong>N$ <?php echo number_format($p_amount, 2); ?></strong> to <strong><?php echo esc_js($p_name); ?></strong> (<?php echo esc_js($p_bank); ?>)?<br><div style=\'margin-top:0.75rem; padding: 0.5rem 0.75rem; background:#F1F5F9; border-radius:6px; font-size:0.85rem; color:#334155;\'><strong>EFT Trace Reference:</strong> ' + ref + '</div>',
                                                    confirmText: '✓ Disburse Funds',
                                                    theme: 'success',
                                                    icon: '💰'
                                                });">
                                                    Disburse EFT &rarr;
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- 4. Recent Platform Orders & Transactions -->
        <div style="background: #fff; border: 1px solid var(--ep-slate-200); border-radius: 16px; overflow: hidden; box-shadow: var(--ep-shadow-sm);">
            <div style="padding: 1.5rem 2rem; background: var(--ep-navy); color: #fff; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
                <div>
                    <h2 style="font-size: 1.3rem; font-weight: 800; margin: 0 0 0.25rem 0;">Real-Time Financial Transactions</h2>
                    <p style="color: #94A3B8; font-size: 0.88rem; margin: 0;">Audited customer bookings settled across Namibian payment rails.</p>
                </div>
                <div style="display: flex; gap: 0.75rem; align-items: center; flex-wrap: wrap;">
                    <input type="text" id="adminOrderSearch" onkeyup="filterAdminOrders()" placeholder="Search ref, customer, event..." style="padding: 0.45rem 0.85rem; border-radius: 6px; border: 1px solid rgba(255,255,255,0.25); background: rgba(255,255,255,0.08); color: #fff; font-size: 0.84rem; min-width: 210px;">
                    <a href="<?php echo esc_url(admin_url('admin-post.php?action=ep_export_sales_csv&nonce=' . wp_create_nonce('ep_export_sales'))); ?>" class="ep-btn ep-btn-sm" style="background: rgba(255,255,255,0.1); color: #fff; border: 1px solid rgba(255,255,255,0.2);">
                        📥 Download CSV Audit
                    </a>
                </div>
            </div>

            <div style="padding: 1.25rem 1.5rem;">
                <?php if (empty($recent_orders)) : ?>
                    <p style="color: #64748B; text-align: center; padding: 2rem;">No orders recorded yet.</p>
                <?php else : ?>
                    <div style="overflow-x: auto;">
                        <table id="adminOrdersTable" style="width: 100%; border-collapse: collapse; font-size: 0.88rem; text-align: left;">
                            <thead>
                                <tr style="border-bottom: 2px solid var(--ep-slate-200); color: #64748B; font-size: 0.76rem; text-transform: uppercase;">
                                    <th style="padding: 0.65rem 0.6rem;">Order Ref</th>
                                    <th style="padding: 0.65rem 0.6rem;">Customer</th>
                                    <th style="padding: 0.65rem 0.6rem;">Event</th>
                                    <th style="padding: 0.65rem 0.6rem;">Total Paid</th>
                                    <th style="padding: 0.65rem 0.6rem;">Commission</th>
                                    <th style="padding: 0.65rem 0.6rem;">Status</th>
                                    <th style="padding: 0.65rem 0.6rem; text-align: right;">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($recent_orders as $ord) :
                                    $o_num   = get_post_meta($ord->ID, '_ep_order_number', true) ?: 'ORD-' . $ord->ID;
                                    $c_name  = get_post_meta($ord->ID, '_ep_order_customer_name', true) ?: 'Customer';
                                    $c_mail  = get_post_meta($ord->ID, '_ep_order_customer_email', true);
                                    $ev_id   = get_post_meta($ord->ID, '_ep_order_event_id', true);
                                    $ev_name = get_the_title($ev_id) ?: 'Premier Event';
                                    $o_tot   = floatval(get_post_meta($ord->ID, '_ep_order_total', true));
                                    $o_stat  = get_post_meta($ord->ID, '_ep_order_payment_status', true) ?: 'completed';
                                    $o_com   = floatval(get_post_meta($ord->ID, '_ep_order_commission_amount', true) ?: get_post_meta($ord->ID, '_ep_order_commission', true));
                                    if ($o_com <= 0 && $o_tot > 0) {
                                        $saved_rate = get_post_meta($ord->ID, '_ep_order_commission_rate', true);
                                        $fallback_rate = ($saved_rate !== '' && is_numeric($saved_rate)) ? floatval($saved_rate) : floatval(get_option('ep_default_commission_rate', 5.0));
                                        $o_com = round($o_tot * ($fallback_rate / 100), 2);
                                    }
                                ?>
                                    <tr class="admin-order-row" style="border-bottom: 1px solid var(--ep-slate-200);">
                                        <td style="padding: 0.75rem 0.6rem; white-space: nowrap;">
                                            <code style="font-weight: 800; color: #00B4D8;"><?php echo esc_html($o_num); ?></code>
                                            <div style="font-size: 0.76rem; color: #64748B;"><?php echo esc_html(get_the_date('j M Y, H:i', $ord->ID)); ?></div>
                                        </td>
                                        <td style="padding: 0.75rem 0.6rem; max-width: 210px; word-break: break-word;">
                                            <strong><?php echo esc_html($c_name); ?></strong>
                                            <div style="font-size: 0.76rem; color: #64748B;"><?php echo esc_html($c_mail); ?></div>
                                        </td>
                                        <td style="padding: 0.75rem 0.6rem; max-width: 220px;">
                                            <strong style="color: var(--ep-navy);"><?php echo esc_html($ev_name); ?></strong>
                                        </td>
                                        <td style="padding: 0.75rem 0.6rem; white-space: nowrap;">
                                            <strong>N$ <?php echo number_format($o_tot, 2); ?></strong>
                                        </td>
                                        <td style="padding: 0.75rem 0.6rem; color: #047857; font-weight: 700; white-space: nowrap;">
                                            +N$ <?php echo number_format($o_com, 2); ?>
                                        </td>
                                        <td style="padding: 0.75rem 0.6rem; white-space: nowrap;">
                                            <?php if ($o_stat === 'refunded') : ?>
                                                <span style="background: #FEF2F2; color: #991B1B; padding: 3px 8px; border-radius: 6px; font-size: 0.76rem; font-weight: 800;">
                                                    ✕ Refunded
                                                </span>
                                            <?php elseif ($o_stat === 'partially_refunded') : 
                                                $ref_amt = floatval(get_post_meta($ord->ID, '_ep_order_refunded_amount', true));
                                            ?>
                                                <span style="background: #EEF2FF; color: #4338CA; padding: 3px 8px; border-radius: 6px; font-size: 0.76rem; font-weight: 800;" title="Refunded: N$ <?php echo number_format($ref_amt, 2); ?>">
                                                    ↩ Partial Refund (-N$ <?php echo number_format($ref_amt, 2); ?>)
                                                </span>
                                            <?php elseif ($o_stat === 'failed' || $o_stat === 'declined') : ?>
                                                <span style="background: #FEF2F2; color: #DC2626; padding: 3px 8px; border-radius: 6px; font-size: 0.76rem; font-weight: 800;">
                                                    ✕ Failed
                                                </span>
                                            <?php elseif ($o_stat === 'cancelled') : ?>
                                                <span style="background: #F1F5F9; color: #475569; padding: 3px 8px; border-radius: 6px; font-size: 0.76rem; font-weight: 800;">
                                                    ⊘ Cancelled
                                                </span>
                                            <?php elseif ($o_stat === 'pending') : ?>
                                                <span style="background: #FFFBEB; color: #92400E; padding: 3px 8px; border-radius: 6px; font-size: 0.76rem; font-weight: 800;">
                                                    ⏳ Pending
                                                </span>
                                            <?php else : ?>
                                                <span style="background: rgba(16,185,129,0.1); color: #065F46; padding: 3px 8px; border-radius: 6px; font-size: 0.76rem; font-weight: 800;">
                                                    ✓ Successful
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                        <td style="padding: 0.75rem 0.6rem; text-align: right; white-space: nowrap;">
                                            <?php if ($o_stat !== 'refunded') : ?>
                                                <button type="button" class="ep-btn ep-btn-sm" style="background: #FEE2E2; color: #DC2626; font-weight: 700; font-size: 0.78rem;" onclick="openAdminRefundModal('<?php echo esc_js($ord->ID); ?>', '<?php echo esc_js($o_num); ?>', <?php echo floatval($o_tot); ?>)">
                                                    Refund
                                                </button>
                                            <?php else : ?>
                                                <span style="font-size: 0.78rem; color: #94A3B8;">Voided</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- 5. Platform Commission Configuration & Registered Organiser Control (SOW Section 10) -->
        <div class="ep-form-grid-2" style="display: grid; grid-template-columns: 1fr 1.6fr; gap: 2rem; align-items: start;">
            <!-- Commission Rate Card -->
            <div style="background: #fff; border: 1px solid var(--ep-slate-200); border-radius: 16px; overflow: hidden; box-shadow: var(--ep-shadow-sm);">
                <div style="padding: 1.25rem 1.75rem; background: var(--ep-navy); color: #fff;">
                    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem;">
                        <h2 style="font-size: 1.15rem; font-weight: 800; margin: 0;">Platform Commission Engine</h2>
                        <span style="background: rgba(16,185,129,0.2); color: #34D399; font-size: 0.75rem; font-weight: 700; padding: 2px 8px; border-radius: 999px; border: 1px solid rgba(52,211,153,0.3);">
                            Default: 5% per Ticket Sold
                        </span>
                    </div>
                    <p style="color: #94A3B8; font-size: 0.82rem; margin: 0.25rem 0 0 0;">Adjust platform fee percentage dynamically while preserving past transaction records.</p>
                </div>
                <div style="padding: 1.5rem 1.75rem;">
                    <?php 
                    $curr_comm_rate = floatval(get_option('ep_default_commission_rate', 5.0)); 
                    $comm_history   = get_option('ep_commission_rate_history', []);
                    ?>
                    <form method="POST" action="">
                        <?php wp_nonce_field('ep_admin_action', 'ep_admin_nonce'); ?>
                        <input type="hidden" name="ep_admin_action" value="update_commission_rate">
                        
                        <div style="margin-bottom: 0.75rem;">
                            <label style="display: block; font-size: 0.84rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.4rem;">Platform Commission Rate (%) *</label>
                            <div style="display: flex; gap: 0.75rem; align-items: center;">
                                <input type="number" step="0.1" min="0" max="50" name="default_commission_rate" value="<?php echo esc_attr($curr_comm_rate); ?>" required style="flex: 1; padding: 0.65rem 0.9rem; border: 1px solid var(--ep-slate-200); border-radius: 8px; font-size: 1.1rem; font-weight: 800; color: var(--ep-navy);">
                                <button type="submit" class="ep-btn ep-btn-primary ep-btn-sm" style="white-space: nowrap;">Save Rate &rarr;</button>
                            </div>
                        </div>

                        <div style="margin-bottom: 0.75rem;">
                            <label style="display: block; font-size: 0.78rem; font-weight: 600; color: #64748B; margin-bottom: 0.25rem;">Rate Adjustment Note (Audit Trail)</label>
                            <input type="text" name="rate_change_note" placeholder="e.g. Standard 5% per client agreement" style="width: 100%; padding: 0.5rem 0.75rem; border: 1px solid var(--ep-slate-200); border-radius: 6px; font-size: 0.82rem;">
                        </div>

                        <div style="background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 8px; padding: 0.75rem; font-size: 0.78rem; color: #475569; line-height: 1.5;">
                            🔒 <strong>Historical Preservation Guarantee:</strong> Updating this rate immediately applies to all future ticket sales. All existing completed orders, customer receipts, and historical organiser payouts permanently retain their original stamped commission rates.
                        </div>
                    </form>

                    <!-- Historical Rate Audit Trail -->
                    <?php if (!empty($comm_history)) : ?>
                        <div style="margin-top: 1.25rem; padding-top: 1rem; border-top: 1px dashed var(--ep-slate-200);">
                            <span style="font-size: 0.75rem; font-weight: 700; text-transform: uppercase; color: #64748B; display: block; margin-bottom: 0.5rem;">
                                📜 Rate Change Audit Trail (Preserved History)
                            </span>
                            <div style="max-height: 140px; overflow-y: auto; border: 1px solid #E2E8F0; border-radius: 6px;">
                                <table style="width: 100%; border-collapse: collapse; font-size: 0.75rem;">
                                    <thead>
                                        <tr style="background: #F1F5F9; color: #475569; text-align: left;">
                                            <th style="padding: 4px 8px;">Date</th>
                                            <th style="padding: 4px 8px;">Rate Change</th>
                                            <th style="padding: 4px 8px;">Admin</th>
                                            <th style="padding: 4px 8px;">Note</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach (array_reverse(array_slice($comm_history, -5)) as $h) : ?>
                                            <tr style="border-bottom: 1px solid #F1F5F9;">
                                                <td style="padding: 4px 8px; color: #64748B;"><?php echo esc_html(substr($h['date'], 0, 10)); ?></td>
                                                <td style="padding: 4px 8px; font-weight: 700; color: var(--ep-teal-dark);">
                                                    <?php echo esc_html($h['old_rate']); ?>% &rarr; <?php echo esc_html($h['new_rate']); ?>%
                                                </td>
                                                <td style="padding: 4px 8px;"><?php echo esc_html($h['admin']); ?></td>
                                                <td style="padding: 4px 8px; color: #64748B;"><?php echo esc_html($h['note'] ?? '—'); ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Registered Organisers Management -->
            <div style="background: #fff; border: 1px solid var(--ep-slate-200); border-radius: 16px; overflow: hidden; box-shadow: var(--ep-shadow-sm);">
                <div style="padding: 1.25rem 1.75rem; background: var(--ep-navy); color: #fff; display: flex; justify-content: space-between; align-items: center;">
                    <div>
                        <h2 style="font-size: 1.15rem; font-weight: 800; margin: 0 0 0.2rem 0;">Registered Organisers</h2>
                        <p style="color: #94A3B8; font-size: 0.82rem; margin: 0;">Suspend or reactivate accredited promoter accounts.</p>
                    </div>
                </div>
                <div style="padding: 1rem 1.25rem; max-height: 280px; overflow: auto;">
                    <?php
                    $reg_organisers = get_users(['role__in' => ['event_organiser', 'ep_organiser'], 'number' => 50]);
                    if (empty($reg_organisers)) : ?>
                        <p style="color: #64748B; text-align: center; margin: 1rem 0;">No registered organisers yet.</p>
                    <?php else : ?>
                        <table style="width: 100%; border-collapse: collapse; font-size: 0.84rem; text-align: left;">
                            <thead>
                                <tr style="border-bottom: 1px solid var(--ep-slate-200); color: #64748B; font-size: 0.74rem; text-transform: uppercase;">
                                    <th style="padding: 0.45rem;">Organiser</th>
                                    <th style="padding: 0.45rem;">Status</th>
                                    <th style="padding: 0.45rem; text-align: right;">Access</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($reg_organisers as $ro) :
                                    $ro_st = get_user_meta($ro->ID, '_ep_organiser_status', true) ?: 'approved';
                                    $is_susp = ($ro_st === 'suspended');
                                ?>
                                    <tr style="border-bottom: 1px solid var(--ep-slate-100);">
                                        <td style="padding: 0.55rem 0.45rem; max-width: 220px; word-break: break-word;">
                                            <strong style="color: var(--ep-navy);"><?php echo esc_html($ro->display_name ?: $ro->user_login); ?></strong>
                                            <div style="font-size: 0.74rem; color: #64748B;"><?php echo esc_html($ro->user_email); ?></div>
                                        </td>
                                        <td style="padding: 0.55rem 0.45rem; white-space: nowrap;">
                                            <span style="padding: 2px 8px; border-radius: 999px; font-size: 0.74rem; font-weight: 700; background: <?php echo $is_susp ? '#FEF2F2' : '#ECFDF5'; ?>; color: <?php echo $is_susp ? '#991B1B' : '#065F46'; ?>;">
                                                <?php echo $is_susp ? 'Suspended' : 'Active'; ?>
                                            </span>
                                        </td>
                                        <td style="padding: 0.55rem 0.45rem; text-align: right; white-space: nowrap;">
                                            <form method="POST" action="" style="display: inline;">
                                                <?php wp_nonce_field('ep_admin_action', 'ep_admin_nonce'); ?>
                                                <input type="hidden" name="ep_admin_action" value="toggle_organiser_status">
                                                <input type="hidden" name="organiser_user_id" value="<?php echo esc_attr($ro->ID); ?>">
                                                <input type="hidden" name="new_org_status" value="<?php echo $is_susp ? 'approved' : 'suspended'; ?>">
                                                <button type="submit" class="ep-btn ep-btn-sm" style="font-size: 0.74rem; padding: 0.25rem 0.65rem; background: <?php echo $is_susp ? '#10B981' : '#FEE2E2'; ?>; color: <?php echo $is_susp ? '#fff' : '#DC2626'; ?>;">
                                                    <?php echo $is_susp ? 'Reactivate' : 'Suspend'; ?>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <script>
        function filterAdminOrders() {
            const q = (document.getElementById('adminOrderSearch').value || '').toLowerCase().trim();
            document.querySelectorAll('#adminOrdersTable .admin-order-row').forEach(row => {
                row.style.display = (!q || row.textContent.toLowerCase().includes(q)) ? '' : 'none';
            });
        }
        </script>

    </div>

</div>

<!-- Admin Action Confirmation Modal (Custom Branded Dialog) -->
<div id="epAdminConfirmModal" style="display: none; position: fixed; inset: 0; background: rgba(6, 14, 32, 0.72); backdrop-filter: blur(6px); z-index: 99999; align-items: center; justify-content: center; padding: 1.5rem; transition: all 0.25s ease;">
    <div style="background: #ffffff; border-radius: 20px; max-width: 480px; width: 100%; box-shadow: 0 25px 60px rgba(0,0,0,0.35); border: 1px solid var(--ep-slate-200); overflow: hidden; animation: epModalPop 0.22s cubic-bezier(0.16, 1, 0.3, 1);">
        <div style="padding: 2rem 2rem 1.25rem; text-align: center;">
            <div id="epModalIconBadge" style="width: 60px; height: 60px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; font-size: 1.85rem; margin-bottom: 1rem; background: rgba(16,185,129,0.12); color: #059669;">
                ✓
            </div>
            <h3 id="epModalTitle" style="font-size: 1.35rem; font-weight: 800; color: var(--ep-navy); margin: 0 0 0.5rem 0;">
                Confirm Action
            </h3>
            <div id="epModalMessage" style="font-size: 0.95rem; color: #475569; margin: 0; line-height: 1.55;">
                Are you sure you want to proceed with this administrative action?
            </div>
        </div>
        <div style="padding: 1.25rem 2rem 1.75rem; background: #F8FAFC; border-top: 1px solid #E2E8F0; display: flex; gap: 0.75rem; justify-content: flex-end;">
            <button type="button" onclick="closeAdminConfirmModal()" class="ep-btn ep-btn-sm" style="background: #ffffff; color: #475569; border: 1px solid #CBD5E1; font-weight: 600; padding: 0.6rem 1.35rem; border-radius: 8px; cursor: pointer; transition: all 0.15s ease;">
                Cancel
            </button>
            <button type="button" id="epModalConfirmBtn" onclick="executeAdminConfirmedAction()" class="ep-btn ep-btn-sm" style="background: #10B981; color: #ffffff; font-weight: 700; padding: 0.6rem 1.6rem; border-radius: 8px; border: none; cursor: pointer; box-shadow: 0 4px 14px rgba(16,185,129,0.3); transition: all 0.15s ease;">
                Confirm
            </button>
        </div>
    </div>
</div>

<style>
@keyframes epModalPop {
    from { opacity: 0; transform: scale(0.92) translateY(12px); }
    to { opacity: 1; transform: scale(1) translateY(0); }
}
</style>

<script>
let epPendingActionForm = null;

function openAdminConfirmModal(formElement, config) {
    epPendingActionForm = formElement;
    
    const modal = document.getElementById('epAdminConfirmModal');
    const iconBadge = document.getElementById('epModalIconBadge');
    const title = document.getElementById('epModalTitle');
    const msg = document.getElementById('epModalMessage');
    const btn = document.getElementById('epModalConfirmBtn');
    
    title.textContent = config.title || 'Confirm Action';
    msg.innerHTML = config.message || 'Are you sure you want to proceed?';
    btn.textContent = config.confirmText || 'Confirm';
    
    if (config.theme === 'danger') {
        iconBadge.innerHTML = config.icon || '⚠️';
        iconBadge.style.background = 'rgba(239, 68, 68, 0.12)';
        iconBadge.style.color = '#DC2626';
        btn.style.background = '#DC2626';
        btn.style.boxShadow = '0 4px 14px rgba(220, 38, 38, 0.3)';
    } else {
        iconBadge.innerHTML = config.icon || '✓';
        iconBadge.style.background = 'rgba(16, 185, 129, 0.12)';
        iconBadge.style.color = '#059669';
        btn.style.background = '#10B981';
        btn.style.boxShadow = '0 4px 14px rgba(16, 185, 129, 0.3)';
    }
    
    modal.style.display = 'flex';
}

function closeAdminConfirmModal() {
    const modal = document.getElementById('epAdminConfirmModal');
    if (modal) modal.style.display = 'none';
    epPendingActionForm = null;
}

function executeAdminConfirmedAction() {
    if (epPendingActionForm) {
        const formToSubmit = epPendingActionForm;
        closeAdminConfirmModal();
        formToSubmit.submit();
    }
}

// Close on backdrop click
document.addEventListener('click', function(e) {
    const modal = document.getElementById('epAdminConfirmModal');
    if (e.target === modal) {
        closeAdminConfirmModal();
    }
});

// Close on Escape key
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        closeAdminConfirmModal();
        closeAdminRefundModal();
    }
});

let epCurrentOrderTotal = 0;

function openAdminRefundModal(orderId, orderNum, orderTotal) {
    epCurrentOrderTotal = parseFloat(orderTotal) || 0;
    document.getElementById('epRefundOrderId').value = orderId;
    document.getElementById('epRefundOrderNum').textContent = orderNum;
    document.getElementById('epRefundOrderTotal').textContent = 'N$ ' + epCurrentOrderTotal.toFixed(2);
    
    // Reset to full refund by default
    document.getElementById('refundTypeFull').checked = true;
    toggleRefundType('full');
    
    const modal = document.getElementById('epAdminRefundModal');
    if (modal) modal.style.display = 'flex';
}

function closeAdminRefundModal() {
    const modal = document.getElementById('epAdminRefundModal');
    if (modal) modal.style.display = 'none';
}

function toggleRefundType(type) {
    const group = document.getElementById('epPartialAmountGroup');
    const input = document.getElementById('epRefundAmountInput');
    if (type === 'partial') {
        if (group) group.style.display = 'block';
        if (input) {
            input.required = true;
            input.max = (epCurrentOrderTotal - 0.01).toFixed(2);
            if (!input.value || parseFloat(input.value) >= epCurrentOrderTotal) {
                input.value = (epCurrentOrderTotal / 2).toFixed(2);
            }
            input.focus();
        }
    } else {
        if (group) group.style.display = 'none';
        if (input) {
            input.required = false;
            input.value = '';
        }
    }
}
</script>

<!-- Admin Refund Management Modal (Full & Partial Refund Support - SOW Section 7 & 10) -->
<div id="epAdminRefundModal" style="display: none; position: fixed; inset: 0; background: rgba(6, 14, 32, 0.72); backdrop-filter: blur(6px); z-index: 99999; align-items: center; justify-content: center; padding: 1.5rem;">
    <div style="background: #ffffff; border-radius: 20px; max-width: 500px; width: 100%; box-shadow: 0 25px 60px rgba(0,0,0,0.35); border: 1px solid var(--ep-slate-200); overflow: hidden; animation: epModalPop 0.22s cubic-bezier(0.16, 1, 0.3, 1);">
        <form method="POST" action="" id="epRefundForm">
            <?php wp_nonce_field('ep_admin_action', 'ep_admin_nonce'); ?>
            <input type="hidden" name="ep_admin_action" value="refund_order">
            <input type="hidden" name="order_id" id="epRefundOrderId" value="">
            
            <div style="padding: 1.75rem 2rem 1.25rem;">
                <div style="display: flex; align-items: center; gap: 0.75rem; margin-bottom: 0.75rem;">
                    <div style="width: 44px; height: 44px; border-radius: 50%; background: #FEE2E2; color: #DC2626; display: flex; align-items: center; justify-content: center; font-size: 1.35rem;">
                        ↩️
                    </div>
                    <div>
                        <span style="font-size: 0.75rem; font-weight: 800; text-transform: uppercase; color: #DC2626; letter-spacing: 0.5px;">Order Payment Status</span>
                        <h3 style="font-size: 1.25rem; font-weight: 800; color: var(--ep-navy); margin: 0;">Process Order Refund</h3>
                    </div>
                </div>

                <div style="background: var(--ep-slate-50); border: 1px solid var(--ep-slate-200); border-radius: 10px; padding: 0.85rem 1rem; margin-bottom: 1.25rem; font-size: 0.88rem;">
                    <div style="display: flex; justify-content: space-between; margin-bottom: 0.25rem;">
                        <span style="color: #64748B;">Order Reference:</span>
                        <strong id="epRefundOrderNum" style="color: var(--ep-navy); font-family: monospace;">ORD-XXXX</strong>
                    </div>
                    <div style="display: flex; justify-content: space-between;">
                        <span style="color: #64748B;">Total Settled:</span>
                        <strong id="epRefundOrderTotal" style="color: #047857; font-weight: 800;">N$ 0.00</strong>
                    </div>
                </div>

                <!-- Refund Type Selection (SOW 7: Full vs Partial Refund) -->
                <div style="margin-bottom: 1.15rem;">
                    <label style="display: block; font-size: 0.85rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.5rem;">Refund Type</label>
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 0.75rem;">
                        <label style="display: flex; align-items: center; gap: 0.5rem; border: 1px solid var(--ep-slate-200); padding: 0.65rem 0.85rem; border-radius: 8px; cursor: pointer; font-size: 0.85rem; font-weight: 600; background: #fff;" onclick="toggleRefundType('full')">
                            <input type="radio" name="refund_type" value="full" checked id="refundTypeFull" onchange="toggleRefundType('full')">
                            <span>Full Refund</span>
                        </label>
                        <label style="display: flex; align-items: center; gap: 0.5rem; border: 1px solid var(--ep-slate-200); padding: 0.65rem 0.85rem; border-radius: 8px; cursor: pointer; font-size: 0.85rem; font-weight: 600; background: #fff;" onclick="toggleRefundType('partial')">
                            <input type="radio" name="refund_type" value="partial" id="refundTypePartial" onchange="toggleRefundType('partial')">
                            <span>Partial Refund</span>
                        </label>
                    </div>
                </div>

                <!-- Partial Amount Input (Hidden when Full) -->
                <div id="epPartialAmountGroup" style="display: none; margin-bottom: 1.15rem;">
                    <label style="display: block; font-size: 0.85rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">Partial Refund Amount (NAD) *</label>
                    <div style="position: relative;">
                        <span style="position: absolute; left: 0.9rem; top: 50%; transform: translateY(-50%); font-weight: 700; color: #64748B;">N$</span>
                        <input type="number" step="0.01" min="0.01" id="epRefundAmountInput" name="refund_amount" placeholder="0.00" style="width: 100%; padding: 0.65rem 0.9rem 0.65rem 2.5rem; border: 1px solid var(--ep-slate-200); border-radius: 8px; font-size: 0.95rem; font-weight: 700;">
                    </div>
                    <small style="color: #64748B; font-size: 0.76rem; display: block; margin-top: 0.25rem;">Status will be updated to "Partially Refunded". Passes remain valid unless separately revoked.</small>
                </div>

                <div style="margin-bottom: 0.5rem;">
                    <label style="display: block; font-size: 0.85rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">Reason / Audit Note</label>
                    <input type="text" name="refund_reason" placeholder="e.g. Single ticket cancellation / customer request" style="width: 100%; padding: 0.65rem 0.9rem; border: 1px solid var(--ep-slate-200); border-radius: 8px; font-size: 0.88rem;">
                </div>
            </div>

            <div style="padding: 1.25rem 2rem 1.75rem; background: #F8FAFC; border-top: 1px solid #E2E8F0; display: flex; gap: 0.75rem; justify-content: flex-end;">
                <button type="button" onclick="closeAdminRefundModal()" class="ep-btn ep-btn-sm" style="background: #ffffff; color: #475569; border: 1px solid #CBD5E1; font-weight: 600; padding: 0.6rem 1.35rem; border-radius: 8px; cursor: pointer;">
                    Cancel
                </button>
                <button type="submit" class="ep-btn ep-btn-sm" style="background: #DC2626; color: #ffffff; font-weight: 700; padding: 0.6rem 1.6rem; border-radius: 8px; border: none; cursor: pointer; box-shadow: 0 4px 14px rgba(220,38,38,0.3);">
                    Execute Refund &rarr;
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Admin Create / Edit Non-Ticketed Free Public Event Modal -->
<div id="epAdminNonTicketedModal" style="display: none; position: fixed; inset: 0; background: rgba(6, 14, 32, 0.75); backdrop-filter: blur(6px); z-index: 99999; align-items: center; justify-content: center; padding: 1.5rem; overflow-y: auto;">
    <div style="background: #ffffff; border-radius: 20px; max-width: 720px; width: 100%; max-height: 92vh; overflow-y: auto; box-shadow: 0 25px 60px rgba(0,0,0,0.35); border: 1px solid var(--ep-slate-200); animation: epModalPop 0.22s cubic-bezier(0.16, 1, 0.3, 1);">
        <form id="epAdminNtForm" method="POST" enctype="multipart/form-data" style="margin: 0;">
            <?php wp_nonce_field('ep_admin_action', 'ep_admin_nonce'); ?>
            <input type="hidden" name="ep_admin_action" id="nt_form_action" value="create_non_ticketed_event">
            <input type="hidden" name="nt_event_id" id="nt_event_id" value="0">

            <div style="padding: 1.5rem 2rem; background: linear-gradient(135deg, #064E3B 0%, #0B1B3D 100%); color: #ffffff; display: flex; justify-content: space-between; align-items: center;">
                <div>
                    <span style="display: inline-block; background: rgba(16,185,129,0.2); color: #6EE7B7; font-size: 0.72rem; font-weight: 800; padding: 2px 8px; border-radius: 999px; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 4px;">
                        Super Admin Event Uploader
                    </span>
                    <h3 id="nt_modal_title" style="margin: 0; font-size: 1.35rem; font-weight: 800;">Upload Non-Ticketed Free Public Event</h3>
                </div>
                <button type="button" onclick="closeAdminNonTicketedModal()" style="background: rgba(255,255,255,0.12); border: none; color: #fff; width: 34px; height: 34px; border-radius: 50%; font-size: 1.25rem; cursor: pointer;">&times;</button>
            </div>

            <div style="padding: 1.75rem 2rem; display: flex; flex-direction: column; gap: 1.15rem;">
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem;">
                    <div>
                        <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">Event Type *</label>
                        <select name="nt_event_type" id="nt_event_type" style="width: 100%; padding: 0.7rem 0.9rem; border: 1px solid var(--ep-slate-200); border-radius: 8px; font-size: 0.92rem; background: #F8FAFC; font-weight: 700;">
                            <option value="non_ticketed" selected>Non-Ticketed (Free Entry – No Ticket Required)</option>
                            <option value="ticketed">Ticketed Event</option>
                        </select>
                    </div>
                    <div>
                        <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">Publish Status *</label>
                        <select name="nt_event_status" id="nt_event_status" style="width: 100%; padding: 0.7rem 0.9rem; border: 1px solid var(--ep-slate-200); border-radius: 8px; font-size: 0.92rem; background: #fff;">
                            <option value="publish" selected>Publish Live Immediately</option>
                            <option value="draft">Save as Draft</option>
                        </select>
                    </div>
                </div>

                <div>
                    <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">Event Title *</label>
                    <input type="text" name="nt_event_title" id="nt_event_title" required placeholder="e.g. Windhoek Community Heritage Day" style="width: 100%; padding: 0.7rem 0.9rem; border: 1px solid var(--ep-slate-200); border-radius: 8px; font-size: 0.95rem;">
                </div>

                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem;">
                    <div>
                        <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">Category *</label>
                        <select name="nt_event_category" id="nt_event_category" required style="width: 100%; padding: 0.7rem 0.9rem; border: 1px solid var(--ep-slate-200); border-radius: 8px; font-size: 0.92rem; background: #fff;">
                            <option value="">Select Category</option>
                            <?php foreach ($admin_categories as $cat) : ?>
                                <option value="<?php echo esc_attr($cat->slug); ?>"><?php echo esc_html($cat->name); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">Town / Region *</label>
                        <select name="nt_event_town" id="nt_event_town" required style="width: 100%; padding: 0.7rem 0.9rem; border: 1px solid var(--ep-slate-200); border-radius: 8px; font-size: 0.92rem; background: #fff;">
                            <?php foreach ($admin_towns as $t_slug => $t_label) : ?>
                                <option value="<?php echo esc_attr($t_slug); ?>"><?php echo esc_html($t_label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 1rem;">
                    <div>
                        <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">Event Date *</label>
                        <input type="date" name="nt_event_date" id="nt_event_date" required style="width: 100%; padding: 0.7rem 0.9rem; border: 1px solid var(--ep-slate-200); border-radius: 8px; font-size: 0.92rem;">
                    </div>
                    <div>
                        <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">Start Time *</label>
                        <input type="time" name="nt_event_start_time" id="nt_event_start_time" value="09:00" required style="width: 100%; padding: 0.7rem 0.9rem; border: 1px solid var(--ep-slate-200); border-radius: 8px; font-size: 0.92rem;">
                    </div>
                    <div>
                        <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">End Time *</label>
                        <input type="time" name="nt_event_end_time" id="nt_event_end_time" value="17:00" required style="width: 100%; padding: 0.7rem 0.9rem; border: 1px solid var(--ep-slate-200); border-radius: 8px; font-size: 0.92rem;">
                    </div>
                </div>

                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem;">
                    <div>
                        <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">Venue Name *</label>
                        <input type="text" name="nt_event_venue" id="nt_event_venue" required placeholder="e.g. Zoo Park Amphitheatre" style="width: 100%; padding: 0.7rem 0.9rem; border: 1px solid var(--ep-slate-200); border-radius: 8px; font-size: 0.92rem;">
                    </div>
                    <div>
                        <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">Street / Physical Address</label>
                        <input type="text" name="nt_event_address" id="nt_event_address" placeholder="e.g. Independence Avenue, Windhoek" style="width: 100%; padding: 0.7rem 0.9rem; border: 1px solid var(--ep-slate-200); border-radius: 8px; font-size: 0.92rem;">
                    </div>
                </div>

                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem;">
                    <div>
                        <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">Contact Details (Phone / Email)</label>
                        <input type="text" name="nt_event_contact" id="nt_event_contact" placeholder="e.g. +264 61 290 2000 / info@town.na" style="width: 100%; padding: 0.7rem 0.9rem; border: 1px solid var(--ep-slate-200); border-radius: 8px; font-size: 0.92rem;">
                    </div>
                    <div>
                        <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">Poster Image Upload</label>
                        <input type="file" name="nt_event_poster_file" accept="image/*" style="width: 100%; padding: 0.5rem 0.75rem; border: 1px solid var(--ep-slate-200); border-radius: 8px; font-size: 0.85rem; background: #fff;">
                    </div>
                </div>

                <div>
                    <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">Or Poster Image URL (Optional)</label>
                    <input type="url" name="nt_event_poster" id="nt_event_poster" placeholder="https://domain.com.na/poster.jpg" style="width: 100%; padding: 0.65rem 0.9rem; border: 1px solid var(--ep-slate-200); border-radius: 8px; font-size: 0.88rem;">
                </div>

                <div>
                    <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">Event Description</label>
                    <textarea name="nt_event_description" id="nt_event_description" rows="4" placeholder="Describe the public event, programme highlights, and free entry details..." style="width: 100%; padding: 0.7rem 0.9rem; border: 1px solid var(--ep-slate-200); border-radius: 8px; font-size: 0.92rem;"></textarea>
                </div>

                <div style="background: #ECFDF5; border: 1px solid #A7F3D0; border-radius: 10px; padding: 0.85rem 1rem; font-size: 0.85rem; color: #065F46;">
                    <strong>✓ Non-Ticketed Mode:</strong> No ticket tiers, pricing, checkout, or QR codes will be generated. The public listing will display <strong>FREE ENTRY – NO TICKET REQUIRED</strong>.
                </div>
            </div>

            <div style="padding: 1.25rem 2rem 1.75rem; background: #F8FAFC; border-top: 1px solid #E2E8F0; display: flex; gap: 0.75rem; justify-content: flex-end;">
                <button type="button" onclick="closeAdminNonTicketedModal()" class="ep-btn ep-btn-sm" style="background: #ffffff; color: #475569; border: 1px solid #CBD5E1; font-weight: 600; padding: 0.6rem 1.35rem; border-radius: 8px; cursor: pointer;">
                    Cancel
                </button>
                <button type="submit" id="nt_submit_btn" class="ep-btn ep-btn-sm" style="background: #10B981; color: #ffffff; font-weight: 800; padding: 0.65rem 1.65rem; border-radius: 8px; border: none; cursor: pointer;">
                    Publish Public Event &rarr;
                </button>
            </div>
        </form>
    </div>
</div>

<script>
function openAdminNonTicketedModal(data) {
    const modal = document.getElementById('epAdminNonTicketedModal');
    const form = document.getElementById('epAdminNtForm');
    if (!modal || !form) return;

    if (data && data.id) {
        document.getElementById('nt_form_action').value = 'edit_non_ticketed_event';
        document.getElementById('nt_event_id').value = data.id;
        document.getElementById('nt_modal_title').textContent = 'Edit Non-Ticketed Public Event';
        document.getElementById('nt_submit_btn').textContent = 'Save Changes →';
        document.getElementById('nt_event_type').value = data.event_type || 'non_ticketed';
        document.getElementById('nt_event_status').value = data.status || 'publish';
        document.getElementById('nt_event_title').value = data.title || '';
        document.getElementById('nt_event_category').value = data.category || '';
        document.getElementById('nt_event_town').value = data.town || 'windhoek';
        document.getElementById('nt_event_date').value = data.date || '';
        document.getElementById('nt_event_start_time').value = data.start_time || '09:00';
        document.getElementById('nt_event_end_time').value = data.end_time || '17:00';
        document.getElementById('nt_event_venue').value = data.venue || '';
        document.getElementById('nt_event_address').value = data.address || '';
        document.getElementById('nt_event_contact').value = data.contact || '';
        document.getElementById('nt_event_poster').value = data.poster || '';
        document.getElementById('nt_event_description').value = data.description || '';
    } else {
        form.reset();
        document.getElementById('nt_form_action').value = 'create_non_ticketed_event';
        document.getElementById('nt_event_id').value = '0';
        document.getElementById('nt_event_type').value = 'non_ticketed';
        document.getElementById('nt_event_status').value = 'publish';
        document.getElementById('nt_modal_title').textContent = 'Upload Non-Ticketed Free Public Event';
        document.getElementById('nt_submit_btn').textContent = 'Publish Public Event →';
    }

    modal.style.display = 'flex';
}

function closeAdminNonTicketedModal() {
    const modal = document.getElementById('epAdminNonTicketedModal');
    if (modal) modal.style.display = 'none';
}

function filterAdminTowns() {
    const q = (document.getElementById('epAdminTownSearch')?.value || '').trim().toLowerCase();
    const st = (document.getElementById('epAdminTownStatusFilter')?.value || '').trim().toLowerCase();
    document.querySelectorAll('.ep-admin-town-row').forEach(row => {
        const hay = row.getAttribute('data-search') || '';
        const rst = row.getAttribute('data-status') || '';
        const matchQ = !q || hay.includes(q);
        const matchS = !st || rst === st;
        row.style.display = (matchQ && matchS) ? '' : 'none';
    });
}

function openAdminEditTownModal(termId, name, region) {
    const modal = document.getElementById('epAdminEditTownModal');
    document.getElementById('epEditTownId').value = termId;
    document.getElementById('epEditTownName').value = name || '';
    document.getElementById('epEditTownRegion').value = region || '';
    if (modal) modal.style.display = 'flex';
}

function closeAdminEditTownModal() {
    const modal = document.getElementById('epAdminEditTownModal');
    if (modal) modal.style.display = 'none';
}
</script>

<!-- Admin Edit Town Modal -->
<div id="epAdminEditTownModal" style="display: none; position: fixed; inset: 0; background: rgba(6, 14, 32, 0.72); backdrop-filter: blur(6px); z-index: 99999; align-items: center; justify-content: center; padding: 1.5rem;">
    <div style="background: #ffffff; border-radius: 18px; max-width: 440px; width: 100%; box-shadow: 0 25px 60px rgba(0,0,0,0.35); border: 1px solid var(--ep-slate-200); overflow: hidden;">
        <div style="padding: 1.25rem 1.5rem; background: #0F172A; color: #fff; display: flex; justify-content: space-between; align-items: center;">
            <h3 style="margin: 0; font-size: 1.1rem; font-weight: 800; color: #fff;">Edit Town &amp; Region</h3>
            <button type="button" onclick="closeAdminEditTownModal()" style="background: none; border: none; color: #94A3B8; font-size: 1.4rem; cursor: pointer;">&times;</button>
        </div>
        <form method="POST" style="padding: 1.5rem; display: flex; flex-direction: column; gap: 1rem;">
            <?php wp_nonce_field('ep_admin_action', 'ep_admin_nonce'); ?>
            <input type="hidden" name="ep_admin_action" value="edit_town">
            <input type="hidden" name="town_term_id" id="epEditTownId" value="">
            <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">Town Name *</label>
                <input type="text" name="town_name" id="epEditTownName" required style="width: 100%; padding: 0.65rem 0.85rem; border: 1px solid #CBD5E1; border-radius: 8px; font-size: 0.92rem;">
            </div>
            <div>
                <label style="display: block; font-size: 0.82rem; font-weight: 700; color: var(--ep-navy); margin-bottom: 0.35rem;">Region</label>
                <input type="text" name="town_region" id="epEditTownRegion" placeholder="e.g. Oshana" style="width: 100%; padding: 0.65rem 0.85rem; border: 1px solid #CBD5E1; border-radius: 8px; font-size: 0.92rem;">
            </div>
            <div style="display: flex; gap: 0.65rem; justify-content: flex-end; margin-top: 0.25rem;">
                <button type="button" onclick="closeAdminEditTownModal()" class="ep-btn ep-btn-outline ep-btn-sm">Cancel</button>
                <button type="submit" class="ep-btn ep-btn-primary ep-btn-sm">Save Changes</button>
            </div>
        </form>
    </div>
</div>
</script>

<?php
get_footer();
