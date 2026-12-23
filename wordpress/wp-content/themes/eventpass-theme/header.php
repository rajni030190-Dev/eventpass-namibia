<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="profile" href="https://gmpg.org/xfn/11">
    <?php
    global $wp;
    $ep_current_url = home_url(add_query_arg([], $wp->request ?? ''));
    $ep_og_title = wp_get_document_title();
    $ep_og_desc = 'Discover premier live music, cultural festivals, sports, and business conferences across Namibia. Secure online ticketing with instant QR passes.';
    $ep_og_image = get_template_directory_uri() . '/assets/images/hero/concert-lights.jpg';
    $ep_og_type = 'website';

    if (is_singular('ep_event')) {
        $ep_ev_id = get_the_ID();
        $ep_og_type = 'article';
        $ep_desc_meta = get_post_meta($ep_ev_id, '_ep_event_description', true);
        if (!empty($ep_desc_meta)) {
            $ep_og_desc = wp_strip_all_tags(wp_trim_words($ep_desc_meta, 28));
        }
        $ep_poster_meta = get_post_meta($ep_ev_id, '_ep_event_poster', true);
        if (!empty($ep_poster_meta)) {
            $ep_og_image = $ep_poster_meta;
        }
    }
    ?>
    <meta name="description" content="<?php echo esc_attr($ep_og_desc); ?>">
    <link rel="canonical" href="<?php echo esc_url($ep_current_url); ?>">
    <!-- OpenGraph / Social Metadata -->
    <meta property="og:site_name" content="EventPass Namibia">
    <meta property="og:type" content="<?php echo esc_attr($ep_og_type); ?>">
    <meta property="og:title" content="<?php echo esc_attr($ep_og_title); ?>">
    <meta property="og:description" content="<?php echo esc_attr($ep_og_desc); ?>">
    <meta property="og:url" content="<?php echo esc_url($ep_current_url); ?>">
    <meta property="og:image" content="<?php echo esc_url($ep_og_image); ?>">
    <!-- Twitter Cards -->
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="<?php echo esc_attr($ep_og_title); ?>">
    <meta name="twitter:description" content="<?php echo esc_attr($ep_og_desc); ?>">
    <meta name="twitter:image" content="<?php echo esc_url($ep_og_image); ?>">
    <!-- Favicon & Site Icons -->
    <link rel="icon" type="image/png" sizes="32x32" href="<?php echo esc_url(get_template_directory_uri() . '/assets/images/favicon-32x32.png'); ?>">
    <link rel="icon" type="image/png" sizes="16x16" href="<?php echo esc_url(get_template_directory_uri() . '/assets/images/favicon-16x16.png'); ?>">
    <link rel="shortcut icon" href="<?php echo esc_url(get_template_directory_uri() . '/assets/images/favicon.ico'); ?>">
    <link rel="apple-touch-icon" sizes="180x180" href="<?php echo esc_url(get_template_directory_uri() . '/assets/images/apple-touch-icon.png'); ?>">
    <?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>

<div id="page" class="site">
    <!-- Top Announcement Strip -->
    <div class="ep-top-bar" style="background: var(--ep-navy-deep); color: #94A3B8; font-size: 0.75rem; padding: 0.25rem 0; border-bottom: 1px solid rgba(255,255,255,0.06);">
        <div class="container" style="display: flex; justify-content: space-between; align-items: center;">
            <div class="ep-top-left">
                <span>🇳🇦 Namibia's Premier Online Event & Ticketing Marketplace</span>
            </div>
            <div class="ep-top-right" style="display: flex; gap: 1.25rem;">
                <a href="<?php echo esc_url(home_url('/faqs')); ?>" style="color: #94A3B8;">Help & FAQs</a>
                <?php
                $hdr_is_admin = is_user_logged_in() && current_user_can('manage_options');
                $hdr_user     = is_user_logged_in() ? wp_get_current_user() : null;
                $hdr_is_org   = $hdr_user && (in_array('ep_organiser', (array)$hdr_user->roles, true) || in_array('event_organiser', (array)$hdr_user->roles, true) || current_user_can('edit_ep_events'));
                $hdr_can_scan = function_exists('eventpass_user_can_access_scanner') ? eventpass_user_can_access_scanner($hdr_user) : ($hdr_is_admin || $hdr_is_org);
                if ($hdr_can_scan) : ?>
                    <a href="<?php echo esc_url(home_url('/gate-scanner')); ?>" style="color: var(--ep-teal);">Gate Check-In Portal</a>
                <?php endif; ?>
                <?php if ($hdr_is_admin) : ?>
                    <a href="<?php echo esc_url(home_url('/admin-dashboard')); ?>" style="color: #F59E0B;">Platform Admin</a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Main Navigation Header -->
    <header id="masthead" class="ep-site-header">
        <div class="container ep-header-inner">
            <div class="ep-header-brand">
                <a href="<?php echo esc_url(home_url('/')); ?>" class="ep-logo-link">
                    <img src="<?php echo esc_url(get_template_directory_uri() . '/assets/images/logo.png?v=' . EVENTPASS_THEME_VERSION); ?>" alt="EventPass Namibia - Every Event. One Pass." style="height: 56px; width: auto; max-height: 58px;">
                </a>
            </div>

            <!-- Desktop Navigation Links (Hidden on tablet/mobile) -->
            <nav id="site-navigation" class="ep-desktop-nav" aria-label="<?php esc_attr_e('Primary Menu', 'eventpass-namibia'); ?>">
                <ul class="ep-nav-menu">
                    <li><a href="<?php echo esc_url(home_url('/')); ?>" class="ep-nav-link <?php echo is_front_page() ? 'active' : ''; ?>">Home</a></li>
                    <li><a href="<?php echo esc_url(home_url('/explore-events')); ?>" class="ep-nav-link <?php echo is_page('explore-events') ? 'active' : ''; ?>">Explore Events</a></li>
                    <li><a href="<?php echo esc_url(home_url('/categories')); ?>" class="ep-nav-link <?php echo is_page('categories') ? 'active' : ''; ?>">Categories</a></li>
                    <li><a href="<?php echo esc_url(home_url('/how-it-works')); ?>" class="ep-nav-link <?php echo is_page('how-it-works') ? 'active' : ''; ?>">How It Works</a></li>
                    <li><a href="<?php echo esc_url(home_url('/about-us')); ?>" class="ep-nav-link <?php echo is_page('about-us') ? 'active' : ''; ?>">About Us</a></li>
                    <li><a href="<?php echo esc_url(home_url('/contact-us')); ?>" class="ep-nav-link <?php echo is_page('contact-us') ? 'active' : ''; ?>">Contact Us</a></li>
                </ul>
            </nav>

            <!-- Desktop Action CTAs (Hidden on tablet/mobile) -->
            <div class="ep-header-actions">
                <a href="<?php echo esc_url(home_url('/list-your-event')); ?>" class="ep-btn ep-btn-outline ep-btn-sm" style="border-color: var(--ep-teal); color: var(--ep-teal-dark);">
                    <span>List Your Event</span>
                </a>
                <?php if ( is_user_logged_in() ) : 
                    $curr_user = wp_get_current_user();
                    $short_name = explode(' ', trim($curr_user->display_name ?: $curr_user->user_login))[0];
                    $dash_url = home_url('/customer-dashboard');
                    if (current_user_can('manage_options')) {
                        $dash_url = home_url('/admin-dashboard');
                    } elseif (in_array('ep_organiser', (array)$curr_user->roles) || in_array('event_organiser', (array)$curr_user->roles)) {
                        $dash_url = home_url('/organiser-dashboard');
                    }
                ?>
                    <a href="<?php echo esc_url($dash_url); ?>" class="ep-btn ep-btn-secondary ep-btn-sm">
                        <span>👤 <?php echo esc_html( $short_name ); ?></span>
                    </a>
                    <a href="<?php echo esc_url( wp_logout_url( home_url('/login?loggedout=1') ) ); ?>" class="ep-btn ep-btn-sm" style="background: rgba(239,68,68,0.1); color: #DC2626; border: 1px solid rgba(239,68,68,0.25);">
                        <span>Sign Out</span>
                    </a>
                <?php else : ?>
                    <a href="<?php echo esc_url(home_url('/login')); ?>" class="ep-btn ep-btn-secondary ep-btn-sm">
                        <span>Sign In</span>
                    </a>
                <?php endif; ?>
                <?php if (!is_user_logged_in() || $hdr_is_admin || $hdr_is_org) : ?>
                <a href="<?php echo esc_url(home_url('/organiser-dashboard')); ?>" class="ep-btn ep-btn-primary ep-btn-sm">
                    <span>Organiser Hub</span>
                </a>
                <?php endif; ?>
                <?php if ($hdr_is_admin) :
                    $ep_admin_notifs  = class_exists('EventPass_Notification_Engine') ? EventPass_Notification_Engine::get_admin_notifications() : [];
                    $ep_unread_notifs = class_exists('EventPass_Notification_Engine') ? EventPass_Notification_Engine::get_unread_admin_notification_count() : 0;
                    $ep_notif_nonce   = wp_create_nonce('ep_admin_notif_nonce');
                ?>
                <div style="position: relative;" id="epAdminNotifWrap">
                    <button type="button" id="epAdminNotifBtn" onclick="toggleAdminNotifications(event)" aria-label="Admin Notifications" style="position: relative; width: 38px; height: 38px; border-radius: 10px; background: #F1F5F9; border: 1px solid var(--ep-slate-200); color: var(--ep-navy); display: inline-flex; align-items: center; justify-content: center; cursor: pointer;">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 22c1.1 0 2-.9 2-2h-4c0 1.1.9 2 2 2zm6-6v-5c0-3.07-1.63-5.64-4.5-6.32V4c0-.83-.67-1.5-1.5-1.5s-1.5.67-1.5 1.5v.68C7.64 5.36 6 7.92 6 11v5l-2 2v1h16v-1l-2-2z"/></svg>
                        <span id="epAdminNotifBadge" style="<?php echo $ep_unread_notifs > 0 ? 'display:inline-flex;' : 'display:none;'; ?> position: absolute; top: -6px; right: -6px; min-width: 19px; height: 19px; padding: 0 5px; border-radius: 999px; background: #E11D48; color: #fff; font-size: 0.7rem; font-weight: 800; align-items: center; justify-content: center; box-shadow: 0 2px 6px rgba(225,29,72,0.4);">
                            <?php echo intval($ep_unread_notifs); ?>
                        </span>
                    </button>
                    <div id="epAdminNotifDropdown" style="display: none; position: absolute; right: 0; top: 46px; width: min(360px, 88vw); background: #fff; color: var(--ep-navy); border-radius: 12px; box-shadow: 0 20px 45px rgba(6,14,32,0.22); border: 1px solid var(--ep-slate-200); z-index: 9999; overflow: hidden; text-align: left;">
                        <div style="display: flex; justify-content: space-between; align-items: center; padding: 0.9rem 1.1rem; border-bottom: 1px solid var(--ep-slate-200); background: #F8FAFC;">
                            <div style="display: flex; align-items: center; gap: 0.5rem;">
                                <strong style="font-size: 0.95rem; color: var(--ep-navy);">Notifications</strong>
                                <span id="epAdminNotifHeaderCount" style="<?php echo $ep_unread_notifs > 0 ? 'display:inline-flex;' : 'display:none;'; ?> background: #E11D48; color: #fff; font-size: 0.72rem; font-weight: 800; padding: 2px 7px; border-radius: 6px;">
                                    <?php echo intval($ep_unread_notifs); ?>
                                </span>
                            </div>
                            <button type="button" onclick="markAllAdminNotificationsRead()" style="background: none; border: none; color: #E11D48; font-weight: 700; font-size: 0.8rem; cursor: pointer; padding: 0;">Mark All As Read</button>
                        </div>
                        <div style="max-height: 320px; overflow-y: auto;">
                            <?php if (empty($ep_admin_notifs)) : ?>
                                <div style="padding: 1.5rem 1.1rem; text-align: center; color: #64748B; font-size: 0.88rem;">
                                    You're all caught up! No new notifications.
                                </div>
                            <?php else : ?>
                                <?php foreach ($ep_admin_notifs as $n_item) :
                                    $is_unread = empty($n_item['read']);
                                    $n_id      = $n_item['id'] ?? '';
                                ?>
                                    <a href="<?php echo esc_url($n_item['url'] ?? home_url('/admin-dashboard/#ep-pending-events')); ?>"
                                       onclick="markOneAdminNotificationRead('<?php echo esc_js($n_id); ?>', this)"
                                       class="ep-admin-notif-item"
                                       style="display: block; padding: 0.85rem 1.1rem; border-bottom: 1px solid #F1F5F9; text-decoration: none; color: inherit; background: <?php echo $is_unread ? '#FFF1F2' : '#ffffff'; ?>;">
                                        <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 0.5rem;">
                                            <strong style="font-size: 0.85rem; color: var(--ep-navy);"><?php echo esc_html($n_item['title'] ?? 'Notification'); ?></strong>
                                            <?php if ($is_unread) : ?>
                                                <span class="ep-notif-dot" style="width: 8px; height: 8px; border-radius: 50%; background: #E11D48; flex-shrink: 0; margin-top: 5px;"></span>
                                            <?php endif; ?>
                                        </div>
                                        <div style="font-size: 0.82rem; color: #475569; margin-top: 0.25rem; line-height: 1.4;">
                                            <?php echo esc_html($n_item['message'] ?? ''); ?>
                                        </div>
                                        <div style="font-size: 0.74rem; color: #94A3B8; margin-top: 0.3rem;">
                                            <?php echo esc_html($n_item['created_at'] ?? ''); ?>
                                        </div>
                                    </a>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <script>
                function toggleAdminNotifications(e) {
                    if (e) e.stopPropagation();
                    const dd = document.getElementById('epAdminNotifDropdown');
                    if (!dd) return;
                    dd.style.display = (dd.style.display === 'none' || !dd.style.display) ? 'block' : 'none';
                }
                function updateAdminNotifBadges(unread) {
                    const badge = document.getElementById('epAdminNotifBadge');
                    const hdrCount = document.getElementById('epAdminNotifHeaderCount');
                    [badge, hdrCount].forEach(el => {
                        if (!el) return;
                        if (unread > 0) {
                            el.textContent = unread;
                            el.style.display = 'inline-flex';
                        } else {
                            el.style.display = 'none';
                        }
                    });
                }
                function markAllAdminNotificationsRead() {
                    const body = new URLSearchParams({
                        action: 'ep_admin_mark_notifications_read',
                        nonce: '<?php echo esc_js($ep_notif_nonce); ?>',
                        notif_id: ''
                    });
                    fetch('<?php echo esc_url(admin_url('admin-ajax.php')); ?>', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                        body: body.toString()
                    }).then(r => r.json()).then(res => {
                        if (res && res.success) {
                            updateAdminNotifBadges(res.data ? res.data.unread : 0);
                            document.querySelectorAll('.ep-admin-notif-item').forEach(item => {
                                item.style.background = '#ffffff';
                                const dot = item.querySelector('.ep-notif-dot');
                                if (dot) dot.remove();
                            });
                        }
                    }).catch(() => {});
                }
                function markOneAdminNotificationRead(notifId, el) {
                    if (el) {
                        el.style.background = '#ffffff';
                        const dot = el.querySelector('.ep-notif-dot');
                        if (dot) dot.remove();
                    }
                    const dd = document.getElementById('epAdminNotifDropdown');
                    if (dd) dd.style.display = 'none';
                    const body = new URLSearchParams({
                        action: 'ep_admin_mark_notifications_read',
                        nonce: '<?php echo esc_js($ep_notif_nonce); ?>',
                        notif_id: notifId || ''
                    });
                    fetch('<?php echo esc_url(admin_url('admin-ajax.php')); ?>', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                        body: body.toString()
                    }).then(r => r.json()).then(res => {
                        if (res && res.success) {
                            updateAdminNotifBadges(res.data ? res.data.unread : 0);
                        }
                    }).catch(() => {});
                }
                document.addEventListener('click', function(e) {
                    const wrap = document.getElementById('epAdminNotifWrap');
                    const dd = document.getElementById('epAdminNotifDropdown');
                    if (wrap && dd && !wrap.contains(e.target)) {
                        dd.style.display = 'none';
                    }
                });
                </script>
                <?php endif; ?>
            </div>

            <!-- Mobile Hamburger Toggle Button (Shown on mobile/tablet) -->
            <button type="button" class="ep-mobile-toggle" id="epMobileToggle" aria-label="Toggle navigation" onclick="toggleMobileMenu()">
                <span class="ep-hamburger-bar"></span>
                <span class="ep-hamburger-bar"></span>
                <span class="ep-hamburger-bar"></span>
            </button>
        </div>

        <!-- Mobile Navigation Drawer -->
        <div class="ep-mobile-drawer" id="epMobileDrawer">
            <div class="ep-mobile-drawer-inner">
                <ul class="ep-mobile-nav-list">
                    <li><a href="<?php echo esc_url(home_url('/')); ?>" class="ep-mobile-nav-link <?php echo is_front_page() ? 'active' : ''; ?>"><span>🏠 Home</span> <span>&rarr;</span></a></li>
                    <li><a href="<?php echo esc_url(home_url('/explore-events')); ?>" class="ep-mobile-nav-link <?php echo is_page('explore-events') ? 'active' : ''; ?>"><span>🎟️ Explore Events</span> <span>&rarr;</span></a></li>
                    <li><a href="<?php echo esc_url(home_url('/categories')); ?>" class="ep-mobile-nav-link <?php echo is_page('categories') ? 'active' : ''; ?>"><span>📁 Categories</span> <span>&rarr;</span></a></li>
                    <li><a href="<?php echo esc_url(home_url('/how-it-works')); ?>" class="ep-mobile-nav-link <?php echo is_page('how-it-works') ? 'active' : ''; ?>"><span>💡 How It Works</span> <span>&rarr;</span></a></li>
                    <li><a href="<?php echo esc_url(home_url('/about-us')); ?>" class="ep-mobile-nav-link <?php echo is_page('about-us') ? 'active' : ''; ?>"><span>🇳🇦 About Us</span> <span>&rarr;</span></a></li>
                    <li><a href="<?php echo esc_url(home_url('/contact-us')); ?>" class="ep-mobile-nav-link <?php echo is_page('contact-us') ? 'active' : ''; ?>"><span>📞 Contact Us</span> <span>&rarr;</span></a></li>
                </ul>

                <div class="ep-mobile-action-buttons">
                    <a href="<?php echo esc_url(home_url('/list-your-event')); ?>" class="ep-btn ep-btn-outline ep-btn-md" style="width: 100%; justify-content: center; border-color: var(--ep-teal); color: var(--ep-teal-dark);">
                        + List Your Event
                    </a>
                    <?php if ( is_user_logged_in() ) : 
                        $m_user = wp_get_current_user();
                        $m_dash = home_url('/customer-dashboard');
                        if (current_user_can('manage_options')) {
                            $m_dash = home_url('/admin-dashboard');
                        } elseif (in_array('ep_organiser', (array)$m_user->roles) || in_array('event_organiser', (array)$m_user->roles)) {
                            $m_dash = home_url('/organiser-dashboard');
                        }
                    ?>
                        <a href="<?php echo esc_url($m_dash); ?>" class="ep-btn ep-btn-secondary ep-btn-md" style="width: 100%; justify-content: center;">
                            👤 My Account (<?php echo esc_html( $m_user->display_name ?: $m_user->user_login ); ?>)
                        </a>
                        <a href="<?php echo esc_url( wp_logout_url( home_url('/login?loggedout=1') ) ); ?>" class="ep-btn ep-btn-md" style="width: 100%; justify-content: center; background: rgba(239,68,68,0.1); color: #DC2626; border: 1px solid rgba(239,68,68,0.25);">
                            🚪 Sign Out
                        </a>
                    <?php else : ?>
                        <a href="<?php echo esc_url(home_url('/login')); ?>" class="ep-btn ep-btn-secondary ep-btn-md" style="width: 100%; justify-content: center;">
                            👤 Sign In / Register
                        </a>
                    <?php endif; ?>
                    <?php if (!is_user_logged_in() || $hdr_is_admin || $hdr_is_org) : ?>
                    <a href="<?php echo esc_url(home_url('/organiser-dashboard')); ?>" class="ep-btn ep-btn-primary ep-btn-md" style="width: 100%; justify-content: center;">
                        💼 Organiser Hub
                    </a>
                    <?php endif; ?>
                </div>

                <div class="ep-mobile-drawer-footer">
                    <a href="<?php echo esc_url(home_url('/faqs')); ?>">Help & FAQs</a>
                    <?php if ($hdr_can_scan) : ?>
                        <span>•</span>
                        <a href="<?php echo esc_url(home_url('/gate-scanner')); ?>" style="color: var(--ep-teal-dark); font-weight: 700;">Gate Scanner Portal</a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </header>

    <script>
    function toggleMobileMenu() {
        var toggle = document.getElementById('epMobileToggle');
        var drawer = document.getElementById('epMobileDrawer');
        if (!toggle || !drawer) return;
        toggle.classList.toggle('is-active');
        drawer.classList.toggle('is-open');
    }
    document.addEventListener('click', function(e) {
        var toggle = document.getElementById('epMobileToggle');
        var drawer = document.getElementById('epMobileDrawer');
        if (!toggle || !drawer || !drawer.classList.contains('is-open')) return;
        if (!toggle.contains(e.target) && !drawer.contains(e.target)) {
            toggle.classList.remove('is-active');
            drawer.classList.remove('is-open');
        }
    });
    </script>

    <div id="content" class="site-content">
