<?php
/**
 * Single Event Details Template
 *
 * @package EventPass_Namibia
 */

get_header();

// Determine event ID
$event_id = get_the_ID();
if (!$event_id && isset($_GET['id'])) {
    $event_id = intval($_GET['id']);
}

$event_post = get_post($event_id);

// Check validity and permissions
$can_view = false;
if ($event_post && $event_post->post_type === 'ep_event') {
    if ($event_post->post_status === 'publish') {
        $can_view = true;
    } elseif (is_user_logged_in() && (current_user_can('edit_post', $event_id) || intval($event_post->post_author) === get_current_user_id())) {
        $can_view = true; // Author / Admin preview
    }
}
?>

<?php if (!$can_view || !$event_post) : ?>
    <!-- Event Not Found / Pending Review State -->
    <div class="container" style="padding: 6rem 1.5rem; text-align: center;">
        <span style="font-size: 3.5rem; display: block; margin-bottom: 1rem;">🔒</span>
        <h1 style="font-size: 2rem; font-weight: 800; color: var(--ep-navy); margin-bottom: 0.5rem;">Event Not Available or Pending Approval</h1>
        <p style="color: var(--ep-slate-600); max-width: 500px; margin: 0 auto 2rem; font-size: 1rem; line-height: 1.6;">
            This event listing is currently undergoing administrative verification or has not yet been published live.
        </p>
        <a href="<?php echo esc_url(home_url('/explore-events')); ?>" class="ep-btn ep-btn-primary ep-btn-md">
            <span>&larr; Return to Explore Events</span>
        </a>
    </div>
<?php else : 
    $is_non_ticketed = function_exists('eventpass_is_non_ticketed_event') && eventpass_is_non_ticketed_event($event_id);

    // Extract database attributes
    $title       = get_the_title($event_id);
    $description = apply_filters('the_content', $event_post->post_content);
    if (empty(trim($description))) {
        $default_desc = $is_non_ticketed
            ? 'Join us for this free public community event in Namibia. Entry is open to the public with no ticket or booking required.'
            : 'Join us for this premier Namibian event. Tickets are available online with instant contactless QR verification.';
        $description = get_post_meta($event_id, '_ep_event_description', true) ?: $default_desc;
    }

    $terms       = get_the_terms($event_id, 'ep_event_category');
    $category    = (!empty($terms) && !is_wp_error($terms)) ? $terms[0]->name : 'General Event';
    $cat_slug    = (!empty($terms) && !is_wp_error($terms)) ? $terms[0]->slug : 'general';

    $event_date_range = function_exists('eventpass_get_event_date_range')
        ? eventpass_get_event_date_range($event_id)
        : ['start_date' => get_post_meta($event_id, '_ep_event_date', true), 'end_date' => get_post_meta($event_id, '_ep_event_date', true), 'is_multi_day' => false, 'days' => [], 'display' => (get_post_meta($event_id, '_ep_event_date', true) ?: 'Upcoming 2026')];
    $date_meta   = $event_date_range['display'] ?: 'Upcoming 2026';
    $time_meta   = get_post_meta($event_id, '_ep_event_time', true) ?: 'Gates open 2 hours prior to show';
    $venue_meta  = get_post_meta($event_id, '_ep_event_venue', true) ?: 'Independence Stadium';
    $town_meta   = get_post_meta($event_id, '_ep_event_town', true) ?: 'Windhoek';
    $town_disp   = function_exists('eventpass_get_town_display_name') ? eventpass_get_town_display_name($town_meta, $event_id) : ucwords(str_replace('-', ' ', $town_meta));
    $street_addr = get_post_meta($event_id, '_ep_event_address', true);
    $address     = ($street_addr ? ($street_addr . ', ') : '') . $venue_meta . ', ' . $town_disp . ', Namibia';

    $org_name    = get_post_meta($event_id, '_ep_event_organizer_name', true) ?: (get_post_meta($event_id, '_ep_event_organiser', true) ?: get_the_author_meta('display_name', $event_post->post_author));
    $org_contact = get_post_meta($event_id, '_ep_event_organizer_email', true) ?: (get_post_meta($event_id, '_ep_event_contact', true) ?: 'events@eventpass.com.na');

    // SOW 4.1: Ticket Sales Closing Date
    $closing_meta = get_post_meta($event_id, '_ep_sales_closing_date', true);
    if (!empty($closing_meta)) {
        $sales_closing_date = date('d M Y, H:i', strtotime($closing_meta)) . ' CAT';
    } elseif (!empty($date_meta) && strtotime($date_meta)) {
        $sales_closing_date = date('d M Y', strtotime($date_meta)) . ' at 18:00 CAT (or until sold out)';
    } else {
        $sales_closing_date = 'Closing on event day at gate opening (or until sold out)';
    }

    $thumb_url   = get_the_post_thumbnail_url($event_id, 'full');
    $custom_img  = get_post_meta($event_id, '_ep_event_image', true);
    $image       = $thumb_url ?: ($custom_img ?: get_template_directory_uri() . '/assets/images/hero/concert-lights.jpg');

    // SOW 5.1: Event Terms & Conditions and Refund Policy
    $event_terms = get_post_meta($event_id, '_ep_event_terms', true);
    $event_refund_policy = get_post_meta($event_id, '_ep_event_refund_policy', true);

    // SOW 4.1: Poster & Gallery Image Logic
    $poster_img = get_post_meta($event_id, '_ep_event_poster', true) ?: $image;

    $gallery_meta = get_post_meta($event_id, '_ep_event_gallery', true);
    $gallery_images = [];
    if (!empty($gallery_meta)) {
        if (is_array($gallery_meta)) {
            $gallery_images = $gallery_meta;
        } else {
            $gallery_images = array_filter(array_map('trim', explode(',', $gallery_meta)));
        }
    }

    if (empty($gallery_images)) {
        $attachments = get_attached_media('image', $event_id);
        foreach ($attachments as $att) {
            $att_url = wp_get_attachment_image_url($att->ID, 'large');
            if ($att_url && $att_url !== $poster_img) {
                $gallery_images[] = $att_url;
            }
        }
    }

    if (empty($gallery_images)) {
        $theme_uri = get_template_directory_uri();
        $cat_l = strtolower($category);
        if (strpos($cat_l, 'music') !== false || strpos($cat_l, 'concert') !== false || strpos($cat_l, 'festival') !== false) {
            $gallery_images = [
                $theme_uri . '/assets/images/hero/concert-lights.jpg',
                $theme_uri . '/assets/images/hero/dj-performance.jpg',
                $theme_uri . '/assets/images/hero/festival-crowd.jpg',
            ];
        } elseif (strpos($cat_l, 'sport') !== false || strpos($cat_l, 'outdoor') !== false) {
            $gallery_images = [
                $theme_uri . '/assets/images/hero/sports-stadium.jpg',
                $theme_uri . '/assets/images/hero/festival-crowd.jpg',
                $theme_uri . '/assets/images/hero/concert-lights.jpg',
            ];
        } elseif (strpos($cat_l, 'business') !== false || strpos($cat_l, 'conference') !== false) {
            $gallery_images = [
                $theme_uri . '/assets/images/hero/business-summit.jpg',
                $theme_uri . '/assets/images/hero/festival-crowd.jpg',
                $theme_uri . '/assets/images/hero/cultural-night.jpg',
            ];
        } else {
            $gallery_images = [
                $theme_uri . '/assets/images/hero/cultural-night.jpg',
                $theme_uri . '/assets/images/hero/festival-crowd.jpg',
                $theme_uri . '/assets/images/hero/concert-lights.jpg',
            ];
        }
    }

    // Combined unique media list for Lightbox Carousel Navigation (SOW 4.1)
    $all_lightbox_images = [];
    if (!empty($poster_img)) {
        $all_lightbox_images[] = $poster_img;
    }
    foreach ($gallery_images as $g_url) {
        if (!in_array($g_url, $all_lightbox_images)) {
            $all_lightbox_images[] = $g_url;
        }
    }

    // Retrieve database ticket tiers (ticketed events only)
    $tiers = [];
    if (!$is_non_ticketed) {
        $tiers = eventpass_get_event_tiers($event_id);
        if (empty($tiers)) {
            // Fallback default tier
            $tiers = [
                'general' => [
                    'id'                 => 'general',
                    'name'               => 'General Admission',
                    'price'              => 250.00,
                    'total_quantity'     => 500,
                    'available_quantity' => 500,
                    'sold_quantity'      => 0,
                    'desc'               => 'Standard event entry with access to main arena and food court.'
                ]
            ];
        }
    }

    // Schema.org Event Structured Data (SOW Module 20)
    $schema_offers = [];
    if ($is_non_ticketed) {
        $schema_offers[] = [
            '@type'         => 'Offer',
            'name'          => 'Free Public Entry (No Ticket Required)',
            'price'         => 0,
            'priceCurrency' => 'NAD',
            'availability'  => 'https://schema.org/InStock',
            'url'           => get_permalink($event_id),
        ];
    } else {
        foreach ($tiers as $tier_id => $tier_info) {
            $schema_offers[] = [
                '@type'         => 'Offer',
                'name'          => $tier_info['name'] ?? 'Ticket',
                'price'         => floatval($tier_info['price'] ?? 0),
                'priceCurrency' => 'NAD',
                'availability'  => (intval($tier_info['available_quantity'] ?? 0) > 0) ? 'https://schema.org/InStock' : 'https://schema.org/SoldOut',
                'url'           => get_permalink($event_id),
                'validFrom'     => date('c', strtotime($event_post->post_date)),
            ];
        }
    }

    $schema_event = [
        '@context'            => 'https://schema.org',
        '@type'               => 'Event',
        'name'                => $title,
        'description'         => wp_strip_all_tags(wp_trim_words($description, 50)),
        'startDate'           => $date_meta,
        'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
        'eventStatus'         => 'https://schema.org/EventScheduled',
        'image'               => [$image],
        'location'            => [
            '@type'   => 'Place',
            'name'    => $venue_meta,
            'address' => [
                '@type'           => 'PostalAddress',
                'streetAddress'   => $venue_meta,
                'addressLocality' => $town_meta,
                'addressCountry'  => 'NA',
            ],
        ],
        'organizer'           => [
            '@type' => 'Organization',
            'name'  => $org_name,
            'url'   => home_url('/'),
        ],
        'offers'              => $schema_offers,
    ];
?>

<script type="application/ld+json">
<?php echo wp_json_encode($schema_event, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT); ?>
</script>

    <?php if ($event_post->post_status === 'pending') : ?>
        <div style="background: #FEF3C7; border-bottom: 2px solid #F59E0B; color: #92400E; padding: 0.75rem 1.5rem; text-align: center; font-size: 0.9rem; font-weight: 700;">
            ⚠️ PREVIEW MODE: This event is currently in <strong>Pending Review</strong> status. It is only visible to administrators and the event organiser.
        </div>
    <?php endif; ?>

    <!-- Event Hero Header -->
    <div class="ep-event-hero" style="background: var(--ep-navy-deep); position: relative; color: #ffffff;">
        <div style="height: 380px; position: relative; overflow: hidden;">
            <img src="<?php echo esc_url($image); ?>" alt="<?php echo esc_attr($title); ?>" style="width: 100%; height: 100%; object-fit: cover; opacity: 0.45;">
            <div style="position: absolute; inset: 0; background: linear-gradient(to top, var(--ep-navy-deep) 0%, rgba(11,27,61,0.5) 60%, transparent 100%);"></div>
        </div>

        <div class="container" style="position: relative; margin-top: -160px; padding-bottom: 3.5rem;">
            <div style="max-width: 820px;">
                <div style="display: flex; gap: 0.6rem; flex-wrap: wrap; align-items: center; margin-bottom: 1rem;">
                    <span class="ep-category-badge ep-cat-<?php echo esc_attr($cat_slug); ?>" style="position: static; display: inline-block; font-size: 0.85rem; padding: 0.35rem 0.9rem;">
                        <?php echo esc_html($category); ?>
                    </span>
                    <?php if ($is_non_ticketed) : ?>
                        <span style="background: #059669; color: #ffffff; font-size: 0.8rem; font-weight: 800; padding: 0.35rem 0.95rem; border-radius: 999px; letter-spacing: 0.5px; box-shadow: 0 2px 10px rgba(5,150,105,0.4);">
                            FREE ENTRY – NO TICKET REQUIRED
                        </span>
                    <?php endif; ?>
                </div>
                <h1 style="font-size: clamp(2rem, 4vw, 3rem); font-weight: 900; line-height: 1.2; margin: 0 0 1rem;">
                    <?php echo esc_html($title); ?>
                </h1>

                <div style="display: flex; gap: 2rem; flex-wrap: wrap; color: #E2E8F0; font-size: 0.95rem;">
                    <div style="display: flex; align-items: center; gap: 0.5rem;">
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect><line x1="16" y1="2" x2="16" y2="6"></line><line x1="8" y1="2" x2="8" y2="6"></line><line x1="3" y1="10" x2="21" y2="10"></line></svg>
                        <strong><?php echo esc_html($date_meta); ?></strong>
                    </div>
                    <div style="display: flex; align-items: center; gap: 0.5rem;">
                        <svg width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path><circle cx="12" cy="10" r="3"></circle></svg>
                        <span><?php echo esc_html($address); ?></span>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Event Main Details & Booking Grid -->
    <div class="container" style="padding: 3.5rem 1.5rem 5rem;">
        <div class="ep-single-event-grid" style="display: grid; grid-template-columns: 1.8fr 1.2fr; gap: 3.5rem; align-items: start;">
            
            <!-- Left Column: Details, Venue, Organiser -->
            <div>
                <div style="margin-bottom: 3rem;">
                    <h2 style="font-size: 1.6rem; font-weight: 800; color: var(--ep-navy); margin-bottom: 1rem;">About This Event</h2>
                    <div style="font-size: 1.05rem; line-height: 1.8; color: var(--ep-slate-700);">
                        <?php echo $description; ?>
                    </div>
                </div>

                <!-- SOW 4.1: Official Event Poster -->
                <div style="margin-bottom: 3rem; background: #ffffff; border: 1px solid var(--ep-slate-200); border-radius: var(--ep-radius-lg); padding: 1.75rem; box-shadow: var(--ep-shadow-sm);">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.25rem;">
                        <div>
                            <span style="font-size: 0.8rem; text-transform: uppercase; color: var(--ep-teal-dark); font-weight: 700; letter-spacing: 0.5px;">Official Media</span>
                            <h3 style="font-size: 1.35rem; font-weight: 800; color: var(--ep-navy); margin: 0.2rem 0 0;">Event Poster</h3>
                        </div>
                        <button type="button" onclick="openLightbox('<?php echo esc_url($poster_img); ?>')" class="ep-btn ep-btn-outline ep-btn-sm" style="font-size: 0.8rem; padding: 0.4rem 0.8rem; cursor: pointer;">
                            <span>🔍 View Full Poster</span>
                        </button>
                    </div>
                    <div style="border-radius: 12px; overflow: hidden; background: #0B1B3D; max-height: 480px; display: flex; align-items: center; justify-content: center; cursor: pointer; border: 1px solid rgba(0,0,0,0.06);" onclick="openLightbox('<?php echo esc_url($poster_img); ?>')">
                        <img src="<?php echo esc_url($poster_img); ?>" alt="<?php echo esc_attr($title); ?> - Official Poster" style="width: 100%; height: auto; max-height: 480px; object-fit: contain; display: block; transition: transform 0.3s ease;">
                    </div>
                </div>

                <!-- SOW 4.1: Event Photo Gallery & Highlights -->
                <div style="margin-bottom: 3rem; background: #ffffff; border: 1px solid var(--ep-slate-200); border-radius: var(--ep-radius-lg); padding: 1.75rem; box-shadow: var(--ep-shadow-sm);">
                    <div style="margin-bottom: 1.25rem;">
                        <span style="font-size: 0.8rem; text-transform: uppercase; color: var(--ep-teal-dark); font-weight: 700; letter-spacing: 0.5px;">Visual Experience</span>
                        <h3 style="font-size: 1.35rem; font-weight: 800; color: var(--ep-navy); margin: 0.2rem 0 0;">Event Gallery & Atmosphere</h3>
                    </div>
                    <div class="ep-gallery-grid" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 1rem;">
                        <?php foreach ($gallery_images as $g_idx => $g_img) : ?>
                            <div style="position: relative; border-radius: 10px; overflow: hidden; aspect-ratio: 4/3; cursor: pointer; border: 1px solid var(--ep-slate-200); box-shadow: var(--ep-shadow-sm); background: #0B1B3D;" onclick="openLightbox('<?php echo esc_url($g_img); ?>')">
                                <img src="<?php echo esc_url($g_img); ?>" alt="<?php echo esc_attr($title); ?> Gallery Photo" style="width: 100%; height: 100%; object-fit: cover; display: block; transition: transform 0.3s ease;">
                                <div style="position: absolute; inset: 0; background: rgba(11,27,61,0.4); opacity: 0; transition: opacity 0.2s ease; display: flex; align-items: center; justify-content: center;" onmouseover="this.style.opacity='1'" onmouseout="this.style.opacity='0'">
                                    <span style="background: rgba(255,255,255,0.95); color: var(--ep-navy); font-size: 0.78rem; font-weight: 700; padding: 4px 10px; border-radius: 9999px;">🔍 Zoom Photo</span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div style="margin-bottom: 3rem; background: #ffffff; border: 1px solid var(--ep-slate-200); border-radius: var(--ep-radius-lg); padding: 1.75rem; box-shadow: var(--ep-shadow-sm);">
                    <h3 style="font-size: 1.3rem; font-weight: 800; color: var(--ep-navy); margin-bottom: 1.25rem;">Date, Time & Venue Details</h3>
                    <div class="ep-form-grid-2" style="display: grid; grid-template-columns: 1fr 1fr; gap: 1.5rem;">
                        <div>
                            <span style="font-size: 0.8rem; text-transform: uppercase; color: var(--ep-slate-600); font-weight: 700; display: block; margin-bottom: 0.25rem;">Event Date</span>
                            <strong style="color: var(--ep-navy); font-size: 1rem;"><?php echo esc_html($date_meta); ?></strong>
                            <span style="display: block; font-size: 0.85rem; color: var(--ep-slate-600); margin-top: 0.2rem;"><?php echo esc_html($time_meta); ?></span>
                        </div>
                        <div>
                            <span style="font-size: 0.8rem; text-transform: uppercase; color: var(--ep-slate-600); font-weight: 700; display: block; margin-bottom: 0.25rem;">Venue Location</span>
                            <strong style="color: var(--ep-navy); font-size: 1rem;"><?php echo esc_html($venue_meta); ?></strong>
                            <span style="display: block; font-size: 0.85rem; color: var(--ep-slate-600); margin-top: 0.2rem;">
                                <?php echo esc_html(($street_addr ? $street_addr . ', ' : '') . ucwords(str_replace('-', ' ', $town_meta)) . ', Namibia'); ?>
                            </span>
                        </div>
                    </div>
                </div>

                <!-- SOW 4.1: Event Organiser Information -->
                <div style="background: #ffffff; border: 1px solid var(--ep-slate-200); border-radius: var(--ep-radius-lg); padding: 1.75rem; box-shadow: var(--ep-shadow-sm);">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.25rem;">
                        <div>
                            <span style="font-size: 0.8rem; text-transform: uppercase; color: var(--ep-teal-dark); font-weight: 700; letter-spacing: 0.5px;">Hosted By</span>
                            <h3 style="font-size: 1.35rem; font-weight: 800; color: var(--ep-navy); margin: 0.2rem 0 0;">Event Organiser Information</h3>
                        </div>
                        <span style="background: #ECFDF5; color: #047857; font-size: 0.75rem; font-weight: 800; padding: 4px 10px; border-radius: 999px; border: 1px solid #A7F3D0; display: inline-flex; align-items: center; gap: 4px;">
                            ✓ Verified Organiser
                        </span>
                    </div>

                    <div style="display: flex; gap: 1.15rem; align-items: center;">
                        <div style="width: 56px; height: 56px; border-radius: 50%; background: linear-gradient(135deg, var(--ep-navy) 0%, var(--ep-teal-dark) 100%); color: #ffffff; display: flex; align-items: center; justify-content: center; font-size: 1.5rem; font-weight: 800; flex-shrink: 0; box-shadow: 0 4px 12px rgba(11,27,61,0.18);">
                            <?php echo esc_html(strtoupper(substr($org_name, 0, 1))); ?>
                        </div>
                        <div style="flex: 1;">
                            <strong style="color: var(--ep-navy); font-size: 1.15rem; display: block; line-height: 1.2; margin-bottom: 0.35rem;">
                                <?php echo esc_html($org_name); ?>
                            </strong>
                            <div style="display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap; font-size: 0.88rem; color: var(--ep-slate-600);">
                                <span>Official Host Support:</span>
                                <a href="mailto:<?php echo esc_attr($org_contact); ?>" style="color: var(--ep-teal-dark); font-weight: 600; text-decoration: underline;">
                                    <?php echo esc_html($org_contact); ?>
                                </a>
                            </div>
                        </div>
                    </div>

                    <div style="margin-top: 1.25rem; padding-top: 1rem; border-top: 1px solid var(--ep-slate-100); display: flex; justify-content: space-between; align-items: center; font-size: 0.8rem; color: #64748B;">
                        <span>🛡️ Protected by EventPass Buyer Guarantee</span>
                        <span>Namibia NPS Compliant</span>
                    </div>
                </div>

                <!-- SOW 5.1: Event Terms and Conditions -->
                <div style="margin-top: 1.5rem; background: #ffffff; border: 1px solid var(--ep-slate-200); border-radius: var(--ep-radius-lg); padding: 1.75rem; box-shadow: var(--ep-shadow-sm);">
                    <div style="display: flex; align-items: center; gap: 0.6rem; margin-bottom: 1rem;">
                        <span style="font-size: 1.25rem;">📋</span>
                        <div>
                            <span style="font-size: 0.75rem; text-transform: uppercase; color: var(--ep-teal-dark); font-weight: 700; letter-spacing: 0.5px;">Gate & Admission Rules</span>
                            <h3 style="font-size: 1.25rem; font-weight: 800; color: var(--ep-navy); margin: 0.1rem 0 0;">Event Terms & Conditions</h3>
                        </div>
                    </div>
                    <?php if (!empty($event_terms)) : ?>
                        <div style="color: var(--ep-slate-700); font-size: 0.92rem; line-height: 1.65; white-space: pre-line; background: var(--ep-slate-50); padding: 1rem 1.25rem; border-radius: 10px; border-left: 3px solid var(--ep-teal);">
                            <?php echo esc_html($event_terms); ?>
                        </div>
                    <?php else : ?>
                        <div style="color: var(--ep-slate-600); font-size: 0.9rem; line-height: 1.6; background: var(--ep-slate-50); padding: 1rem 1.25rem; border-radius: 10px;">
                            <ul style="margin: 0; padding-left: 1.25rem; display: flex; flex-direction: column; gap: 0.35rem;">
                                <?php if ($is_non_ticketed) : ?>
                                    <li><strong>FREE ENTRY – NO TICKET REQUIRED:</strong> Open to the public with no booking or QR pass needed.</li>
                                <?php else : ?>
                                    <li>Valid digital QR pass or printed EventPass ticket required for gate entry.</li>
                                <?php endif; ?>
                                <li>Right of admission reserved by event management and venue security.</li>
                                <li>Outside food, alcoholic beverages, and hazardous items are prohibited.</li>
                                <li>Attendees agree to comply with standard venue code of conduct and safety guidelines.</li>
                            </ul>
                        </div>
                    <?php endif; ?>
                    <p style="margin: 0.75rem 0 0; font-size: 0.78rem; color: #64748B;">Subject to the overarching <a href="<?php echo esc_url(home_url('/terms-conditions')); ?>" target="_blank" style="color: var(--ep-teal-dark); text-decoration: underline;">EventPass Namibia Terms of Service</a>.</p>
                </div>

                <?php if (!$is_non_ticketed) : ?>
                <!-- SOW 5.1: Refund & Ticket Cancellation Policy -->
                <div style="margin-top: 1.5rem; background: #ffffff; border: 1px solid var(--ep-slate-200); border-radius: var(--ep-radius-lg); padding: 1.75rem; box-shadow: var(--ep-shadow-sm);">
                    <div style="display: flex; align-items: center; gap: 0.6rem; margin-bottom: 1rem;">
                        <span style="font-size: 1.25rem;">🔄</span>
                        <div>
                            <span style="font-size: 0.75rem; text-transform: uppercase; color: var(--ep-teal-dark); font-weight: 700; letter-spacing: 0.5px;">Buyer Protection Policy</span>
                            <h3 style="font-size: 1.25rem; font-weight: 800; color: var(--ep-navy); margin: 0.1rem 0 0;">Refund & Ticket Cancellation Policy</h3>
                        </div>
                    </div>
                    <?php if (!empty($event_refund_policy)) : ?>
                        <div style="color: var(--ep-slate-700); font-size: 0.92rem; line-height: 1.65; white-space: pre-line; background: var(--ep-slate-50); padding: 1rem 1.25rem; border-radius: 10px; border-left: 3px solid #059669;">
                            <?php echo esc_html($event_refund_policy); ?>
                        </div>
                    <?php else : ?>
                        <div style="color: var(--ep-slate-600); font-size: 0.9rem; line-height: 1.6; background: var(--ep-slate-50); padding: 1rem 1.25rem; border-radius: 10px;">
                            <ul style="margin: 0; padding-left: 1.25rem; display: flex; flex-direction: column; gap: 0.35rem;">
                                <li>Tickets are non-refundable within 48 hours of scheduled event start time.</li>
                                <li>In the event of cancellation or rescheduling by organiser, 100% full refund is issued automatically.</li>
                                <li>Eligible refund requests are processed back to your original bank card / payment method within 3-5 business days.</li>
                            </ul>
                        </div>
                    <?php endif; ?>
                    <p style="margin: 0.75rem 0 0; font-size: 0.78rem; color: #64748B;">For inquiries or dispute assistance, review our <a href="<?php echo esc_url(home_url('/refund-cancellation')); ?>" target="_blank" style="color: var(--ep-teal-dark); text-decoration: underline;">Official Refund Policy</a> or contact support.</p>
                </div>
                <?php endif; ?>
            </div>

            <!-- Right Column: Dedicated Non-Ticketed Info OR Interactive Ticket Selection -->
            <div style="background: #ffffff; border: 1px solid var(--ep-slate-200); border-radius: var(--ep-radius-lg); padding: 2rem; box-shadow: var(--ep-shadow-lg); position: sticky; top: 100px;">
                <?php if ($is_non_ticketed) : ?>
                    <div style="background: #ECFDF5; border: 1px solid #A7F3D0; border-radius: 12px; padding: 1rem 1.25rem; margin-bottom: 1.5rem; text-align: center;">
                        <span style="display: inline-block; background: #059669; color: #ffffff; font-size: 0.75rem; font-weight: 800; padding: 0.3rem 0.85rem; border-radius: 999px; letter-spacing: 0.5px; margin-bottom: 0.5rem;">
                            FREE ENTRY – NO TICKET REQUIRED
                        </span>
                        <h3 style="font-size: 1.3rem; font-weight: 800; color: #064E3B; margin: 0.25rem 0;">Open Public Event</h3>
                        <p style="font-size: 0.88rem; color: #065F46; margin: 0; line-height: 1.55;">
                            No online booking, registration, or payment is required. Simply attend at the venue on the scheduled date.
                        </p>
                    </div>

                    <div style="display: flex; flex-direction: column; gap: 0.9rem; margin-bottom: 1.5rem; font-size: 0.92rem;">
                        <div style="display: flex; justify-content: space-between; gap: 1rem; padding-bottom: 0.75rem; border-bottom: 1px solid var(--ep-slate-100);">
                            <span style="color: #64748B; font-weight: 600;">Date</span>
                            <strong style="color: var(--ep-navy); text-align: right;"><?php echo esc_html($date_meta); ?></strong>
                        </div>
                        <div style="display: flex; justify-content: space-between; gap: 1rem; padding-bottom: 0.75rem; border-bottom: 1px solid var(--ep-slate-100);">
                            <span style="color: #64748B; font-weight: 600;">Time</span>
                            <strong style="color: var(--ep-navy); text-align: right;"><?php echo esc_html($time_meta); ?></strong>
                        </div>
                        <div style="display: flex; justify-content: space-between; gap: 1rem; padding-bottom: 0.75rem; border-bottom: 1px solid var(--ep-slate-100);">
                            <span style="color: #64748B; font-weight: 600;">Town / Region</span>
                            <strong style="color: var(--ep-navy); text-align: right;"><?php echo esc_html(ucwords(str_replace('-', ' ', $town_meta))); ?></strong>
                        </div>
                        <div style="display: flex; justify-content: space-between; gap: 1rem; padding-bottom: 0.75rem; border-bottom: 1px solid var(--ep-slate-100);">
                            <span style="color: #64748B; font-weight: 600;">Venue</span>
                            <strong style="color: var(--ep-navy); text-align: right;"><?php echo esc_html($venue_meta); ?></strong>
                        </div>
                        <?php if (!empty($street_addr)) : ?>
                        <div style="display: flex; justify-content: space-between; gap: 1rem; padding-bottom: 0.75rem; border-bottom: 1px solid var(--ep-slate-100);">
                            <span style="color: #64748B; font-weight: 600;">Address</span>
                            <strong style="color: var(--ep-navy); text-align: right;"><?php echo esc_html($street_addr); ?></strong>
                        </div>
                        <?php endif; ?>
                        <div style="display: flex; justify-content: space-between; gap: 1rem;">
                            <span style="color: #64748B; font-weight: 600;">Contact</span>
                            <strong style="color: var(--ep-teal-dark); text-align: right;"><?php echo esc_html($org_contact); ?></strong>
                        </div>
                    </div>

                    <a href="<?php echo esc_url(home_url('/explore-events')); ?>" class="ep-btn ep-btn-outline" style="width: 100%; justify-content: center;">
                        <span>&larr; Explore More Events</span>
                    </a>
                <?php else :
                    $booking_avail = function_exists('eventpass_get_event_booking_availability')
                        ? eventpass_get_event_booking_availability($event_id)
                        : ['allowed' => true, 'code' => 'open', 'message' => ''];
                    $allow_free_event = get_post_meta($event_id, '_ep_allow_free_ticketed', true) === '1';
                ?>
                <h3 style="font-size: 1.45rem; font-weight: 800; color: var(--ep-navy); margin-bottom: 0.5rem;">Select Your Passes</h3>
                <p style="font-size: 0.88rem; color: var(--ep-slate-600); margin-bottom: 0.85rem;">Passes are issued with unique, contactless QR codes upon booking.</p>

                <!-- Ticket Sales Closing Date -->
                <div style="background: #FFFBEB; border: 1px solid #FDE68A; border-radius: 10px; padding: 0.65rem 0.9rem; margin-bottom: 1.35rem; display: flex; align-items: center; gap: 0.6rem; font-size: 0.83rem; color: #92400E;">
                    <span style="font-size: 1.1rem; line-height: 1;">⏳</span>
                    <div>
                        <strong style="color: #78350F; display: block;">Ticket Sales Closing:</strong>
                        <span><?php echo esc_html($sales_closing_date); ?></span>
                    </div>
                </div>

                <?php if (empty($booking_avail['allowed'])) : ?>
                    <div style="background: #FEF2F2; border: 1px solid #FECACA; border-radius: 12px; padding: 1.15rem 1.25rem; margin-bottom: 1.25rem; color: #991B1B;">
                        <strong style="display: block; font-size: 0.95rem; margin-bottom: 0.3rem;">🎟️ Ticket Booking Unavailable</strong>
                        <p style="margin: 0; font-size: 0.88rem; line-height: 1.5;"><?php echo esc_html($booking_avail['message']); ?></p>
                    </div>
                    <a href="<?php echo esc_url(home_url('/explore-events')); ?>" class="ep-btn ep-btn-outline" style="width: 100%; justify-content: center;">
                        <span>&larr; Browse Available Events</span>
                    </a>
                <?php else : ?>
                <form id="epBookingForm" action="<?php echo esc_url(home_url('/checkout')); ?>" method="POST">
                    <input type="hidden" name="event_id" value="<?php echo esc_attr($event_id); ?>">

                    <div style="display: flex; flex-direction: column; gap: 1.25rem; margin-bottom: 1.75rem;">
                        <?php foreach ($tiers as $tier_key => $tier) : 
                            $tier_id    = $tier['id'] ?? $tier_key;
                            $tier_name  = $tier['name'] ?? 'Tier Pass';
                            $tier_price = floatval($tier['price'] ?? 0);
                            $available  = intval($tier['available_quantity'] ?? 0);
                            $tier_desc  = $tier['desc'] ?? '';
                            $tier_pass_type = class_exists('TicketPassType') ? TicketPassType::normalize($tier['pass_type'] ?? '') : 'single_day';
                            $tier_pass_label = class_exists('TicketPassType') ? TicketPassType::label($tier_pass_type) : 'Single-Day Ticket';
                            $is_sold_out = ($available <= 0);
                            $is_invalid_zero = ($tier_price <= 0 && empty($tier['is_free']) && !$allow_free_event);
                            $is_tier_disabled = ($is_sold_out || $is_invalid_zero);
                        ?>
                            <div style="border: 1px solid var(--ep-slate-200); border-radius: var(--ep-radius-md); padding: 1rem; background: <?php echo $is_tier_disabled ? '#F8FAFC' : 'var(--ep-slate-50)'; ?>;">
                                <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 0.4rem;">
                                    <div>
                                        <div style="display: flex; align-items: center; gap: 0.45rem; flex-wrap: wrap;">
                                            <strong style="font-size: 0.95rem; color: var(--ep-navy);"><?php echo esc_html($tier_name); ?></strong>
                                            <?php if ($tier_pass_type === 'all_days') : ?>
                                                <span style="font-size: 0.7rem; font-weight: 800; padding: 2px 7px; border-radius: 999px; background: rgba(0,180,216,0.14); color: var(--ep-teal-dark);">
                                                    <?php echo esc_html($tier_pass_label); ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <span style="font-size: 0.8rem; color: var(--ep-slate-600); display: block; margin-top: 2px;"><?php echo esc_html($tier_desc); ?></span>
                                    </div>
                                    <div style="text-align: right;">
                                        <span style="font-weight: 800; color: var(--ep-teal-dark); font-size: 1.1rem;"><?php echo $is_invalid_zero ? 'Price Pending' : ('N$ ' . number_format($tier_price, 2)); ?></span>
                                        <?php if ($is_sold_out) : ?>
                                            <span style="display: block; font-size: 0.75rem; color: #DC2626; font-weight: 700;">SOLD OUT</span>
                                        <?php elseif ($is_invalid_zero) : ?>
                                            <span style="display: block; font-size: 0.75rem; color: #B45309; font-weight: 700;">UNAVAILABLE</span>
                                        <?php else : ?>
                                            <span style="display: block; font-size: 0.7rem; color: #64748B;"><?php echo esc_html($available); ?> remaining</span>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <?php if (!empty($event_date_range['is_multi_day']) && !$is_tier_disabled) : ?>
                                    <?php if ($tier_pass_type === 'single_day') : ?>
                                        <div style="margin-top: 0.65rem; background: #ffffff; border: 1px solid var(--ep-slate-200); border-radius: 8px; padding: 0.65rem;">
                                            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.35rem;">
                                                <span style="font-size: 0.75rem; font-weight: 700; color: var(--ep-navy);">Select Attendance Dates *</span>
                                                <span id="ep_days_badge_<?php echo esc_attr($tier_id); ?>" style="font-size: 0.7rem; font-weight: 800; color: var(--ep-teal-dark); background: rgba(0,180,216,0.12); padding: 2px 7px; border-radius: 999px;">1 day selected</span>
                                            </div>
                                            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 0.5rem;">
                                                <div>
                                                    <label style="display: block; font-size: 0.7rem; font-weight: 600; color: #64748B; margin-bottom: 2px;">Start Date</label>
                                                    <select id="start_date_<?php echo esc_attr($tier_id); ?>" name="ticket_start_dates[<?php echo esc_attr($tier_id); ?>]" onchange="epSyncTierDateRange('<?php echo esc_js($tier_id); ?>')" style="width: 100%; padding: 0.4rem 0.5rem; border: 1px solid var(--ep-slate-200); border-radius: 6px; font-size: 0.8rem; background: #fff;">
                                                        <?php foreach ($event_date_range['days'] as $day_opt) : ?>
                                                            <option value="<?php echo esc_attr($day_opt); ?>"><?php echo esc_html(date('D, d M Y', strtotime($day_opt))); ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </div>
                                                <div>
                                                    <label style="display: block; font-size: 0.7rem; font-weight: 600; color: #64748B; margin-bottom: 2px;">End Date</label>
                                                    <select id="end_date_<?php echo esc_attr($tier_id); ?>" name="ticket_end_dates[<?php echo esc_attr($tier_id); ?>]" onchange="epSyncTierDateRange('<?php echo esc_js($tier_id); ?>')" style="width: 100%; padding: 0.4rem 0.5rem; border: 1px solid var(--ep-slate-200); border-radius: 6px; font-size: 0.8rem; background: #fff;">
                                                        <?php foreach ($event_date_range['days'] as $day_opt) : ?>
                                                            <option value="<?php echo esc_attr($day_opt); ?>"><?php echo esc_html(date('D, d M Y', strtotime($day_opt))); ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </div>
                                            </div>
                                        </div>
                                    <?php else : ?>
                                        <div style="margin-top: 0.55rem; font-size: 0.76rem; color: var(--ep-teal-dark); font-weight: 700;">
                                            ✓ Valid for all event days (<?php echo esc_html($event_date_range['start_date'] . ' – ' . $event_date_range['end_date']); ?>)
                                        </div>
                                    <?php endif; ?>
                                <?php endif; ?>

                                <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 0.75rem; padding-top: 0.5rem; border-top: 1px solid rgba(0,0,0,0.06);">
                                    <span style="font-size: 0.8rem; font-weight: 600; color: var(--ep-slate-600);">Quantity:</span>
                                    <?php if ($is_tier_disabled) : ?>
                                        <span style="font-size: 0.8rem; color: #94A3B8; font-style: italic;">Unavailable</span>
                                    <?php else : ?>
                                        <div style="display: flex; align-items: center; gap: 0.5rem;">
                                            <button type="button" class="ep-qty-btn" onclick="updateQty('<?php echo esc_js($tier_id); ?>', -1, <?php echo esc_js($tier_price); ?>)" style="width: 28px; height: 28px; border-radius: 6px; border: 1px solid var(--ep-slate-200); background: #fff; cursor: pointer; font-weight: 700;">-</button>
                                            <input type="number" id="qty_<?php echo esc_attr($tier_id); ?>" name="tickets[<?php echo esc_attr($tier_id); ?>]" value="0" min="0" max="<?php echo min(10, $available); ?>" readonly style="width: 44px; text-align: center; border: 1px solid var(--ep-slate-200); border-radius: 6px; padding: 0.25rem 0; font-weight: 700; background: #fff;">
                                            <button type="button" class="ep-qty-btn" onclick="updateQty('<?php echo esc_js($tier_id); ?>', 1, <?php echo esc_js($tier_price); ?>)" style="width: 28px; height: 28px; border-radius: 6px; border: 1px solid var(--ep-slate-200); background: #fff; cursor: pointer; font-weight: 700;">+</button>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <!-- Booking Summary Subtotal -->
                    <div style="border-top: 2px solid var(--ep-slate-200); padding-top: 1.25rem; margin-bottom: 1.5rem;">
                        <div style="display: flex; justify-content: space-between; font-size: 0.88rem; color: var(--ep-slate-600); margin-bottom: 0.5rem;">
                            <span>Subtotal:</span>
                            <span id="epSubtotal">N$ 0.00</span>
                        </div>
                        <div style="display: flex; justify-content: space-between; font-size: 1.15rem; font-weight: 800; color: var(--ep-navy); border-top: 1px dashed var(--ep-slate-200); padding-top: 0.5rem;">
                            <span>Total (NAD):</span>
                            <span id="epGrandTotal">N$ 0.00</span>
                        </div>
                    </div>

                    <button type="submit" id="epCheckoutBtn" class="ep-btn ep-btn-primary ep-btn-lg" style="width: 100%; justify-content: center; opacity: 0.5; pointer-events: none;">
                        <span>Proceed to Checkout &rarr;</span>
                    </button>

                    <div style="display: flex; flex-direction: column; align-items: center; gap: 0.5rem; margin-top: 1.25rem; padding-top: 1rem; border-top: 1px dashed var(--ep-slate-200);">
                        <span style="font-size: 0.72rem; color: #64748B; font-weight: 600;">Payment Methods Accepted</span>
                        <div style="display: flex; gap: 0.4rem; align-items: center;">
                            <span style="display: inline-flex; align-items: center; font-size: 0.7rem; font-weight: 800; background: #0B1B3D; color: #fff; padding: 2px 7px; border-radius: 4px; letter-spacing: 0.5px;">VISA</span>
                            <span style="display: inline-flex; align-items: center; gap: 3px; font-size: 0.7rem; font-weight: 800; background: #1A1A1A; color: #fff; padding: 2px 7px; border-radius: 4px; letter-spacing: 0.5px;">
                                <span style="color: #EB001B;">●</span><span style="color: #F79E1B; margin-left: -5px;">●</span> MASTERCARD
                            </span>
                            <span style="font-size: 0.72rem; color: #047857; font-weight: 700;">✓ Instant EFT</span>
                        </div>
                    </div>
                </form>
                <?php endif; ?>
                <?php endif; ?>

                <!-- SOW 4.1: Social Media Sharing Functionality -->
                <?php
                $share_url   = rawurlencode(get_permalink($event_id));
                $share_title = rawurlencode('Check out ' . $title . ' on EventPass Namibia!');
                ?>
                <div style="margin-top: 1.5rem; padding-top: 1.25rem; border-top: 1px solid var(--ep-slate-200);">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.75rem;">
                        <span style="font-size: 0.78rem; text-transform: uppercase; color: #64748B; font-weight: 700; letter-spacing: 0.5px;">
                            📢 Share This Event
                        </span>
                        <span style="font-size: 0.72rem; color: var(--ep-teal-dark); font-weight: 600;">Tell Friends</span>
                    </div>

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 0.5rem; margin-bottom: 0.5rem;">
                        <!-- WhatsApp Share (Dominant in Namibia) -->
                        <a href="https://api.whatsapp.com/send?text=<?php echo $share_title . '%20' . $share_url; ?>" target="_blank" rel="noopener noreferrer" style="background: #25D366; color: #ffffff; text-decoration: none; padding: 0.55rem 0.65rem; border-radius: 8px; font-size: 0.8rem; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; gap: 0.35rem; transition: transform 0.15s ease;" onmouseover="this.style.transform='translateY(-2px)'" onmouseout="this.style.transform='translateY(0)'">
                            <svg width="15" height="15" fill="currentColor" viewBox="0 0 24 24"><path d="M12.031 6.172c-3.181 0-5.767 2.586-5.768 5.766-.001 1.298.38 2.27 1.019 3.287l-.711 2.598 2.664-.698c.969.586 1.861.947 3.018.947 3.181 0 5.767-2.587 5.768-5.766.001-3.182-2.585-5.768-5.766-5.768zm0 10.366c-.98 0-1.782-.298-2.548-.773l-.182-.108-1.579.414.421-1.54-.118-.188c-.521-.83-.797-1.56-.796-2.404.001-2.476 2.014-4.489 4.49-4.489 2.476 0 4.49 2.013 4.49 4.489-.001 2.476-2.014 4.489-4.49 4.489zm4.015-3.344c-.22-.11-1.303-.643-1.505-.716-.202-.073-.349-.11-.496.11-.147.22-.57 0.716-.698.863-.129.147-.257.165-.477.055s-.93-.343-1.771-1.093c-.655-.584-1.097-1.306-1.226-1.526-.128-.22-.014-.339.096-.449.099-.099.22-.257.33-.385.11-.128.147-.22.22-.367.073-.147.037-.275-.018-.385s-.496-1.193-.679-1.635c-.179-.43-.361-.371-.496-.378l-.422-.007c-.147 0-.385.055-.587.275s-.771.753-.771 1.836.789 2.129.899 2.276c.11.147 1.553 2.371 3.762 3.324.526.227.936.363 1.256.465.528.168 1.009.144 1.389.088.424-.063 1.303-.533 1.487-1.047.183-.514.183-.955.128-1.047-.055-.092-.202-.147-.422-.257z"/></svg>
                            WhatsApp
                        </a>

                        <!-- Facebook Share -->
                        <a href="https://www.facebook.com/sharer/sharer.php?u=<?php echo $share_url; ?>" target="_blank" rel="noopener noreferrer" style="background: #1877F2; color: #ffffff; text-decoration: none; padding: 0.55rem 0.65rem; border-radius: 8px; font-size: 0.8rem; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; gap: 0.35rem; transition: transform 0.15s ease;" onmouseover="this.style.transform='translateY(-2px)'" onmouseout="this.style.transform='translateY(0)'">
                            <svg width="14" height="14" fill="currentColor" viewBox="0 0 24 24"><path d="M24 12.073c0-6.627-5.373-12-12-12s-12 5.373-12 12c0 5.99 4.388 10.954 10.125 11.854v-8.385H7.078v-3.47h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.47h-2.796v8.385C19.612 23.027 24 18.062 24 12.073z"/></svg>
                            Facebook
                        </a>
                    </div>

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 0.5rem;">
                        <!-- X (Twitter) -->
                        <a href="https://twitter.com/intent/tweet?url=<?php echo $share_url; ?>&text=<?php echo $share_title; ?>" target="_blank" rel="noopener noreferrer" style="background: #0F172A; color: #ffffff; text-decoration: none; padding: 0.55rem 0.65rem; border-radius: 8px; font-size: 0.8rem; font-weight: 700; display: inline-flex; align-items: center; justify-content: center; gap: 0.35rem; transition: transform 0.15s ease;" onmouseover="this.style.transform='translateY(-2px)'" onmouseout="this.style.transform='translateY(0)'">
                            <svg width="13" height="13" fill="currentColor" viewBox="0 0 24 24"><path d="M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-5.214-6.817L4.99 21.75H1.68l7.73-8.835L1.254 2.25H8.08l4.713 6.231zm-1.161 17.52h1.833L7.084 4.126H5.117z"/></svg>
                            Post to X
                        </a>

                        <!-- Copy Link -->
                        <button type="button" onclick="epCopyEventLink(this)" style="background: var(--ep-slate-100); border: 1px solid var(--ep-slate-200); color: var(--ep-navy); padding: 0.55rem 0.65rem; border-radius: 8px; font-size: 0.8rem; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; gap: 0.35rem; transition: background 0.15s ease;">
                            🔗 <span id="copyLinkText">Copy Link</span>
                        </button>
                    </div>

                    <!-- SOW 4.1: Event Terms & Conditions & Refund Policy -->
                    <div style="margin-top: 1rem; padding-top: 0.85rem; border-top: 1px dashed var(--ep-slate-200); display: flex; justify-content: space-between; font-size: 0.74rem; color: #64748B;">
                        <a href="<?php echo esc_url(home_url('/terms-conditions')); ?>" target="_blank" style="color: #64748B; text-decoration: underline;">Event Terms</a>
                        <span>•</span>
                        <a href="<?php echo esc_url(home_url('/refund-cancellation')); ?>" target="_blank" style="color: #64748B; text-decoration: underline;">Refund Policy</a>
                        <span>•</span>
                        <a href="<?php echo esc_url(home_url('/contact-us')); ?>" target="_blank" style="color: #64748B; text-decoration: underline;">Support</a>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
    const tierQuantities = {};
    const tierPrices = {};
    const tierDays = {};

    function epSyncTierDateRange(tierId) {
        const sEl = document.getElementById('start_date_' + tierId);
        const eEl = document.getElementById('end_date_' + tierId);
        if (!sEl || !eEl) return;

        const sVal = sEl.value;
        Array.from(eEl.options).forEach(opt => {
            opt.disabled = (opt.value < sVal);
        });
        if (eEl.value < sVal) {
            eEl.value = sVal;
        }
        const sDt = new Date(sVal + 'T00:00:00');
        const eDt = new Date(eEl.value + 'T00:00:00');
        const days = Math.max(1, Math.round((eDt - sDt) / 86400000) + 1);
        tierDays[tierId] = days;

        const badge = document.getElementById('ep_days_badge_' + tierId);
        if (badge) {
            badge.textContent = days + (days === 1 ? ' day selected' : ' days selected');
        }
        calculateGrandTotal();
    }

    function updateQty(tierId, delta, price) {
        if (!tierQuantities[tierId]) tierQuantities[tierId] = 0;
        tierPrices[tierId] = price;
        if (!tierDays[tierId]) {
            epSyncTierDateRange(tierId);
        }

        const input = document.getElementById('qty_' + tierId);
        if (!input) return;

        const maxQty = parseInt(input.getAttribute('max') || '10');
        let newQty = tierQuantities[tierId] + delta;
        if (newQty < 0) newQty = 0;
        if (newQty > maxQty) newQty = maxQty;

        tierQuantities[tierId] = newQty;
        input.value = newQty;

        calculateGrandTotal();
    }

    function calculateGrandTotal() {
        let subtotal = 0;
        let totalTickets = 0;

        for (const [id, qty] of Object.entries(tierQuantities)) {
            subtotal += qty * (tierPrices[id] || 0) * (tierDays[id] || 1);
            totalTickets += qty;
        }

        const grandTotal = Math.round(subtotal * 100) / 100;
        const fmt = (n) => 'N$ ' + n.toFixed(2).replace(/\d(?=(\d{3})+\.)/g, '$&,');

        const subEl = document.getElementById('epSubtotal');
        if (subEl) subEl.textContent = fmt(subtotal);
        document.getElementById('epGrandTotal').textContent = fmt(grandTotal);
        const btn = document.getElementById('epCheckoutBtn');
        if (btn) {
            if (totalTickets > 0) {
                btn.style.opacity = '1';
                btn.style.pointerEvents = 'auto';
            } else {
                btn.style.opacity = '0.5';
                btn.style.pointerEvents = 'none';
            }
        }
    }
    </script>
    <!-- SOW 4.1: Lightbox Modal for Event Poster & Photo Gallery with Navigation -->
    <div id="epLightboxModal" style="display: none; position: fixed; inset: 0; z-index: 99999; background: rgba(0,0,0,0.92); backdrop-filter: blur(8px); align-items: center; justify-content: center; padding: 1rem; user-select: none;" onclick="closeLightbox(event)">
        
        <!-- Close Button (Top Right) -->
        <button type="button" onclick="closeLightboxDirect()" aria-label="Close" style="position: absolute; top: 1.5rem; right: 1.5rem; background: rgba(255,255,255,0.2); border: 1px solid rgba(255,255,255,0.35); color: #fff; width: 44px; height: 44px; border-radius: 50%; font-size: 1.6rem; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: all 0.2s ease; z-index: 100002; box-shadow: 0 4px 15px rgba(0,0,0,0.5);" onmouseover="this.style.background='rgba(255,255,255,0.4)';" onmouseout="this.style.background='rgba(255,255,255,0.2)';">&times;</button>

        <!-- Previous Button (Move Backward / Left Arrow) -->
        <button type="button" id="epLightboxPrev" onclick="epLightboxStep(-1, event)" aria-label="Previous Image" style="position: absolute; left: 1.5rem; top: 50%; transform: translateY(-50%); background: rgba(15,23,42,0.8); border: 2px solid rgba(255,255,255,0.4); color: #ffffff; width: 54px; height: 54px; border-radius: 50%; font-size: 1.8rem; line-height: 1; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: all 0.2s ease; z-index: 100002; box-shadow: 0 6px 20px rgba(0,0,0,0.6);" onmouseover="this.style.background='var(--ep-teal-dark, #0d9488)'; this.style.borderColor='#fff'; this.style.transform='translateY(-50%) scale(1.1)';" onmouseout="this.style.background='rgba(15,23,42,0.8)'; this.style.borderColor='rgba(255,255,255,0.4)'; this.style.transform='translateY(-50%) scale(1)';">
            &#10094;
        </button>

        <!-- Central Image Viewport -->
        <div style="position: relative; max-width: 86vw; max-height: 85vh; display: flex; align-items: center; justify-content: center;" onclick="event.stopPropagation()">
            <img id="epLightboxImg" src="" alt="Gallery Preview" style="max-width: 86vw; max-height: 84vh; border-radius: 12px; box-shadow: 0 25px 60px rgba(0,0,0,0.85); object-fit: contain; display: block; transition: opacity 0.2s ease;">
        </div>

        <!-- Next Button (Move Forward / Right Arrow) -->
        <button type="button" id="epLightboxNext" onclick="epLightboxStep(1, event)" aria-label="Next Image" style="position: absolute; right: 1.5rem; top: 50%; transform: translateY(-50%); background: rgba(15,23,42,0.8); border: 2px solid rgba(255,255,255,0.4); color: #ffffff; width: 54px; height: 54px; border-radius: 50%; font-size: 1.8rem; line-height: 1; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: all 0.2s ease; z-index: 100002; box-shadow: 0 6px 20px rgba(0,0,0,0.6);" onmouseover="this.style.background='var(--ep-teal-dark, #0d9488)'; this.style.borderColor='#fff'; this.style.transform='translateY(-50%) scale(1.1)';" onmouseout="this.style.background='rgba(15,23,42,0.8)'; this.style.borderColor='rgba(255,255,255,0.4)'; this.style.transform='translateY(-50%) scale(1)';">
            &#10095;
        </button>

        <!-- Bottom Image Counter -->
        <div id="epLightboxCounter" style="position: absolute; bottom: 1.5rem; left: 50%; transform: translateX(-50%); background: rgba(15, 23, 42, 0.85); backdrop-filter: blur(8px); color: #ffffff; padding: 0.4rem 1.25rem; border-radius: 9999px; font-size: 0.85rem; font-weight: 700; border: 1px solid rgba(255,255,255,0.25); letter-spacing: 0.5px; z-index: 100002; box-shadow: 0 4px 15px rgba(0,0,0,0.5);">
            1 / 1
        </div>
    </div>

    <script>
    const epLightboxImages = <?php echo wp_json_encode($all_lightbox_images); ?>;
    let epLightboxCurIdx = 0;

    function updateLightboxDisplay() {
        const img = document.getElementById('epLightboxImg');
        const counter = document.getElementById('epLightboxCounter');
        const prevBtn = document.getElementById('epLightboxPrev');
        const nextBtn = document.getElementById('epLightboxNext');

        if (!img || epLightboxImages.length === 0) return;

        img.style.opacity = '0.35';
        img.src = epLightboxImages[epLightboxCurIdx];
        img.onload = function() {
            img.style.opacity = '1';
        };

        if (counter) {
            counter.textContent = (epLightboxCurIdx + 1) + ' of ' + epLightboxImages.length;
        }

        if (prevBtn && nextBtn) {
            if (epLightboxImages.length <= 1) {
                prevBtn.style.display = 'none';
                nextBtn.style.display = 'none';
                if (counter) counter.style.display = 'none';
            } else {
                prevBtn.style.display = 'flex';
                nextBtn.style.display = 'flex';
                if (counter) counter.style.display = 'block';
            }
        }
    }

    function openLightbox(urlOrIdx) {
        const modal = document.getElementById('epLightboxModal');
        if (!modal) return;

        if (typeof urlOrIdx === 'number') {
            epLightboxCurIdx = urlOrIdx;
        } else if (typeof urlOrIdx === 'string') {
            const foundIdx = epLightboxImages.indexOf(urlOrIdx);
            epLightboxCurIdx = foundIdx !== -1 ? foundIdx : 0;
        } else {
            epLightboxCurIdx = 0;
        }

        updateLightboxDisplay();
        modal.style.display = 'flex';
        document.body.style.overflow = 'hidden';
    }

    function epLightboxStep(dir, e) {
        if (e) e.stopPropagation();
        if (epLightboxImages.length <= 1) return;
        epLightboxCurIdx = (epLightboxCurIdx + dir + epLightboxImages.length) % epLightboxImages.length;
        updateLightboxDisplay();
    }

    function closeLightboxDirect() {
        const modal = document.getElementById('epLightboxModal');
        if (modal) {
            modal.style.display = 'none';
            document.body.style.overflow = '';
        }
    }

    function closeLightbox(e) {
        if (e.target.id === 'epLightboxModal') {
            closeLightboxDirect();
        }
    }

    // Keyboard support: ArrowLeft, ArrowRight, Escape
    document.addEventListener('keydown', function(e) {
        const modal = document.getElementById('epLightboxModal');
        if (!modal || modal.style.display !== 'flex') return;

        if (e.key === 'Escape') {
            closeLightboxDirect();
        } else if (e.key === 'ArrowLeft') {
            epLightboxStep(-1);
        } else if (e.key === 'ArrowRight') {
            epLightboxStep(1);
        }
    });

    // Touch swipe support for mobile
    let epTouchStartX = 0;
    const epModalEl = document.getElementById('epLightboxModal');
    if (epModalEl) {
        epModalEl.addEventListener('touchstart', function(e) {
            if (e.changedTouches && e.changedTouches[0]) {
                epTouchStartX = e.changedTouches[0].screenX;
            }
        }, { passive: true });

        epModalEl.addEventListener('touchend', function(e) {
            if (e.changedTouches && e.changedTouches[0]) {
                const diffX = e.changedTouches[0].screenX - epTouchStartX;
                if (Math.abs(diffX) > 40) {
                    if (diffX > 0) {
                        epLightboxStep(-1); // Swipe right -> Previous
                    } else {
                        epLightboxStep(1);  // Swipe left -> Next
                    }
                }
            }
        }, { passive: true });
    }

    function epCopyEventLink(btn) {
        const textSpan = document.getElementById('copyLinkText');
        if (navigator.clipboard && window.location.href) {
            navigator.clipboard.writeText(window.location.href).then(function() {
                if (textSpan) {
                    textSpan.textContent = '✓ Copied!';
                    setTimeout(function() {
                        textSpan.textContent = 'Copy Link';
                    }, 2500);
                }
            }).catch(function() {
                prompt('Copy this link:', window.location.href);
            });
        } else {
            prompt('Copy this link:', window.location.href);
        }
    }
    </script>
<?php endif; ?>

<?php
get_footer();
