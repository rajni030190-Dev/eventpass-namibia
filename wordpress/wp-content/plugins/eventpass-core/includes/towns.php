<?php
/**
 * Dynamic Town & Location Management (ep_event_town Taxonomy)
 *
 * Replaces static hardcoded town arrays with a database-driven taxonomy,
 * supporting Admin CRUD, Organiser town requests with Pending Approval,
 * duplicate prevention, and safe migration of existing event locations.
 *
 * @package EventPass_Core
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Canonical default Namibian towns & regions for initial seeding.
 *
 * @return array<string, array{name: string, region: string}>
 */
function eventpass_get_default_namibian_towns(): array {
    return [
        'windhoek'      => ['name' => 'Windhoek',      'region' => 'Khomas'],
        'swakopmund'    => ['name' => 'Swakopmund',    'region' => 'Erongo'],
        'walvis-bay'    => ['name' => 'Walvis Bay',    'region' => 'Erongo'],
        'oshakati'      => ['name' => 'Oshakati',      'region' => 'Oshana'],
        'rundu'         => ['name' => 'Rundu',         'region' => 'Kavango East'],
        'katima-mulilo' => ['name' => 'Katima Mulilo', 'region' => 'Zambezi'],
        'otjiwarongo'   => ['name' => 'Otjiwarongo',   'region' => 'Otjozondjupa'],
        'keetmanshoop'  => ['name' => 'Keetmanshoop',  'region' => 'Karas'],
        'luderitz'      => ['name' => 'Lüderitz',      'region' => 'Karas'],
        'gobabis'       => ['name' => 'Gobabis',       'region' => 'Omaheke'],
        'ongwediva'     => ['name' => 'Ongwediva',     'region' => 'Oshana'],
        'tsumeb'        => ['name' => 'Tsumeb',        'region' => 'Oshikoto'],
        'okahandja'     => ['name' => 'Okahandja',     'region' => 'Otjozondjupa'],
        'rehoboth'      => ['name' => 'Rehoboth',      'region' => 'Hardap'],
        'mariental'     => ['name' => 'Mariental',     'region' => 'Hardap'],
        'outapi'        => ['name' => 'Outapi',        'region' => 'Omusati'],
        'opuwo'         => ['name' => 'Opuwo',         'region' => 'Kunene'],
    ];
}

/**
 * Register ep_event_town taxonomy on ep_event.
 */
function eventpass_register_town_taxonomy() {
    register_taxonomy('ep_event_town', ['ep_event'], [
        'hierarchical'      => false,
        'labels'            => [
            'name'          => __('Event Towns', 'eventpass-core'),
            'singular_name' => __('Event Town', 'eventpass-core'),
            'all_items'     => __('All Event Towns', 'eventpass-core'),
            'edit_item'     => __('Edit Town', 'eventpass-core'),
            'update_item'   => __('Update Town', 'eventpass-core'),
            'add_new_item'  => __('Add New Town', 'eventpass-core'),
            'new_item_name' => __('New Town Name', 'eventpass-core'),
            'search_items'  => __('Search Towns', 'eventpass-core'),
        ],
        'show_ui'           => true,
        'show_admin_column' => false,
        'query_var'         => true,
        'rewrite'           => ['slug' => 'event-town', 'with_front' => false],
        'show_in_rest'      => true,
        'rest_base'         => 'event-towns',
        'capabilities'      => [
            'manage_terms' => 'manage_options',
            'edit_terms'   => 'manage_options',
            'delete_terms' => 'manage_options',
            'assign_terms' => 'edit_posts',
        ],
    ]);
}
add_action('init', 'eventpass_register_town_taxonomy', 5);

/**
 * Normalize a town name for case-insensitive duplicate detection.
 */
function eventpass_normalize_town_name(string $name): string {
    $clean = trim(preg_replace('/\s+/', ' ', $name));
    if (function_exists('remove_accents')) {
        $clean = remove_accents($clean);
    }
    return strtolower($clean);
}

/**
 * Find an existing ep_event_town term by slug, exact name, or normalized name.
 *
 * @return WP_Term|null
 */
function eventpass_find_town_term(string $value, int $exclude_term_id = 0) {
    $value = trim($value);
    if ($value === '' || !taxonomy_exists('ep_event_town')) {
        return null;
    }

    // Direct slug match
    $by_slug = get_term_by('slug', sanitize_title($value), 'ep_event_town');
    if ($by_slug instanceof WP_Term && intval($by_slug->term_id) !== $exclude_term_id) {
        return $by_slug;
    }

    // Normalized name comparison across all existing towns
    $needle = eventpass_normalize_town_name($value);
    $terms  = get_terms([
        'taxonomy'   => 'ep_event_town',
        'hide_empty' => false,
    ]);
    if (!is_wp_error($terms) && is_array($terms)) {
        foreach ($terms as $t) {
            if (intval($t->term_id) === $exclude_term_id) {
                continue;
            }
            if (eventpass_normalize_town_name($t->name) === $needle || $t->slug === sanitize_title($value)) {
                return $t;
            }
        }
    }

    return null;
}

/**
 * Seed default Namibian towns and safely migrate existing event _ep_event_town meta.
 */
function eventpass_maybe_migrate_towns() {
    if (!taxonomy_exists('ep_event_town')) {
        return;
    }
    if (get_option('ep_towns_migrated_v1')) {
        return;
    }

    // 1. Seed default 17 towns as Approved
    foreach (eventpass_get_default_namibian_towns() as $slug => $info) {
        $existing = eventpass_find_town_term($slug);
        if (!$existing) {
            $res = wp_insert_term($info['name'], 'ep_event_town', ['slug' => $slug]);
            if (!is_wp_error($res) && !empty($res['term_id'])) {
                $tid = intval($res['term_id']);
                update_term_meta($tid, '_ep_town_status', TownStatus::APPROVED);
                update_term_meta($tid, '_ep_town_region', $info['region']);
                update_term_meta($tid, '_ep_town_submitted_by', 0);
            }
        } else {
            if (get_term_meta($existing->term_id, '_ep_town_status', true) === '') {
                update_term_meta($existing->term_id, '_ep_town_status', TownStatus::APPROVED);
            }
            if (get_term_meta($existing->term_id, '_ep_town_region', true) === '' && !empty($info['region'])) {
                update_term_meta($existing->term_id, '_ep_town_region', $info['region']);
            }
        }
    }

    // 2. Migrate existing ep_event posts safely without altering _ep_event_town
    $events = get_posts([
        'post_type'      => 'ep_event',
        'post_status'    => 'any',
        'posts_per_page' => -1,
        'fields'         => 'ids',
    ]);

    foreach ($events as $ev_id) {
        $raw_town = trim((string) get_post_meta($ev_id, '_ep_event_town', true));
        if ($raw_town === '') {
            continue;
        }
        $term = eventpass_find_town_term($raw_town);
        if (!$term) {
            $pretty_name = ucwords(str_replace('-', ' ', $raw_town));
            $ins = wp_insert_term($pretty_name, 'ep_event_town', ['slug' => sanitize_title($raw_town)]);
            if (!is_wp_error($ins) && !empty($ins['term_id'])) {
                $tid = intval($ins['term_id']);
                update_term_meta($tid, '_ep_town_status', TownStatus::APPROVED);
                update_term_meta($tid, '_ep_town_submitted_by', 0);
                $term = get_term($tid, 'ep_event_town');
            }
        }
        if ($term instanceof WP_Term) {
            wp_set_object_terms($ev_id, intval($term->term_id), 'ep_event_town', false);
        }
    }

    update_option('ep_towns_migrated_v1', '1', true);
}
add_action('init', 'eventpass_maybe_migrate_towns', 22);

/**
 * Create a new town (Admin -> Approved) or submit a town request (Organiser -> Pending Approval).
 *
 * @return array|WP_Error
 */
function eventpass_create_or_submit_town(string $name, string $region = '', int $user_id = 0, bool $allow_admin_approve = false) {
    global $wpdb;

    $clean_name   = sanitize_text_field(trim(preg_replace('/\s+/', ' ', $name)));
    $clean_region = sanitize_text_field(trim(preg_replace('/\s+/', ' ', $region)));

    if ($clean_name === '' || strlen($clean_name) < 2) {
        return new WP_Error('invalid_town_name', __('Please enter a valid town name (at least 2 characters).', 'eventpass-core'));
    }

    $build_duplicate_error = function (WP_Term $existing) {
        $existing_status = get_term_meta($existing->term_id, '_ep_town_status', true) ?: TownStatus::APPROVED;
        $existing_region = (string) get_term_meta($existing->term_id, '_ep_town_region', true);
        $display_name    = $existing_region !== '' ? "{$existing->name} ({$existing_region})" : $existing->name;

        if ($existing_status === TownStatus::APPROVED) {
            $msg = sprintf(__('Town "%s" already exists (Approved) and is already available to select.', 'eventpass-core'), $existing->name);
        } elseif ($existing_status === TownStatus::PENDING) {
            $msg = sprintf(__('Town "%s" already exists (Pending Approval). An administrator can approve it in Towns & Locations.', 'eventpass-core'), $existing->name);
        } else {
            $msg = sprintf(__('Town "%s" already exists (%s).', 'eventpass-core'), $existing->name, TownStatus::label($existing_status));
        }

        return new WP_Error(
            'duplicate_town',
            $msg,
            [
                'existing_term_id' => intval($existing->term_id),
                'slug'             => $existing->slug,
                'display_name'     => $display_name,
                'status'           => $existing_status,
                'status_label'     => TownStatus::label($existing_status),
            ]
        );
    };

    // Acquire per-town advisory lock to serialize simultaneous Admin & Organiser submissions
    $lock_name = 'ep_town_' . md5(eventpass_normalize_town_name($clean_name));
    $locked    = intval($wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock_name))) === 1;

    try {
        // Prevent duplicates (case-insensitive & slug-aware) inside lock
        $existing = eventpass_find_town_term($clean_name);
        if ($existing instanceof WP_Term) {
            return $build_duplicate_error($existing);
        }

        $slug = sanitize_title($clean_name);
        $res  = wp_insert_term($clean_name, 'ep_event_town', ['slug' => $slug]);
        if (is_wp_error($res)) {
            if ($res->get_error_code() === 'term_exists') {
                $existing_fallback = eventpass_find_town_term($clean_name);
                if ($existing_fallback instanceof WP_Term) {
                    return $build_duplicate_error($existing_fallback);
                }
            }
            return $res;
        }

        $term_id = intval($res['term_id']);
        $is_admin_user = $allow_admin_approve && ($user_id > 0 ? user_can($user_id, 'manage_options') : current_user_can('manage_options'));
        $status = $is_admin_user ? TownStatus::APPROVED : TownStatus::PENDING;

        update_term_meta($term_id, '_ep_town_status', $status);
        update_term_meta($term_id, '_ep_town_region', $clean_region);
        update_term_meta($term_id, '_ep_town_submitted_by', $user_id > 0 ? $user_id : get_current_user_id());
        update_term_meta($term_id, '_ep_town_submitted_at', current_time('mysql'));

        $term = get_term($term_id, 'ep_event_town');
        return [
            'term_id'      => $term_id,
            'name'         => $term instanceof WP_Term ? $term->name : $clean_name,
            'slug'         => $term instanceof WP_Term ? $term->slug : $slug,
            'region'       => $clean_region,
            'display_name' => $clean_region !== '' ? "{$clean_name} ({$clean_region})" : $clean_name,
            'status'       => $status,
            'status_label' => TownStatus::label($status),
        ];
    } finally {
        if ($locked) {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
        }
    }
}

/**
 * Edit an existing town's name & region (Admin only) with duplicate check.
 *
 * @return true|WP_Error
 */
function eventpass_update_town(int $term_id, string $name, string $region = '') {
    $term = get_term($term_id, 'ep_event_town');
    if (!$term || is_wp_error($term)) {
        return new WP_Error('town_not_found', __('Town not found.', 'eventpass-core'));
    }

    $clean_name   = sanitize_text_field(trim(preg_replace('/\s+/', ' ', $name)));
    $clean_region = sanitize_text_field(trim(preg_replace('/\s+/', ' ', $region)));
    if ($clean_name === '' || strlen($clean_name) < 2) {
        return new WP_Error('invalid_town_name', __('Town name must be at least 2 characters.', 'eventpass-core'));
    }

    $dup = eventpass_find_town_term($clean_name, $term_id);
    if ($dup instanceof WP_Term) {
        return new WP_Error('duplicate_town', sprintf(__('Another town named "%s" already exists.', 'eventpass-core'), $dup->name));
    }

    $upd = wp_update_term($term_id, 'ep_event_town', ['name' => $clean_name]);
    if (is_wp_error($upd)) {
        return $upd;
    }

    update_term_meta($term_id, '_ep_town_region', $clean_region);
    return true;
}

/**
 * Update a town's status (approved, pending, rejected, inactive).
 */
function eventpass_update_town_status(int $term_id, string $new_status): bool {
    $term = get_term($term_id, 'ep_event_town');
    if (!$term || is_wp_error($term)) {
        return false;
    }
    $allowed = [TownStatus::APPROVED, TownStatus::PENDING, TownStatus::REJECTED, TownStatus::INACTIVE];
    if (!in_array($new_status, $allowed, true)) {
        return false;
    }
    update_term_meta($term_id, '_ep_town_status', $new_status);
    return true;
}

/**
 * Safely delete a town without removing or corrupting associated events.
 * Preserves the town slug and human-readable label on any linked events.
 */
function eventpass_delete_town_safely(int $term_id): bool {
    $term = get_term($term_id, 'ep_event_town');
    if (!$term || is_wp_error($term)) {
        return false;
    }

    $region = get_term_meta($term_id, '_ep_town_region', true);
    $label  = $region !== '' ? "{$term->name} ({$region})" : $term->name;

    // Preserve _ep_event_town & _ep_event_town_label on any associated events
    $linked_events = get_posts([
        'post_type'      => 'ep_event',
        'post_status'    => 'any',
        'posts_per_page' => -1,
        'fields'         => 'ids',
        'tax_query'      => [
            [
                'taxonomy' => 'ep_event_town',
                'field'    => 'term_id',
                'terms'    => $term_id,
            ],
        ],
    ]);

    foreach ($linked_events as $ev_id) {
        if (get_post_meta($ev_id, '_ep_event_town', true) === '') {
            update_post_meta($ev_id, '_ep_event_town', $term->slug);
        }
        update_post_meta($ev_id, '_ep_event_town_label', $label);
    }

    $res = wp_delete_term($term_id, 'ep_event_town');
    return ($res === true);
}

/**
 * Count events associated with a town (both taxonomy & legacy meta).
 */
function eventpass_get_town_events_count(int $term_id, string $slug = ''): int {
    global $wpdb;
    if ($slug === '') {
        $term = get_term($term_id, 'ep_event_town');
        $slug = ($term instanceof WP_Term) ? $term->slug : '';
    }

    $sql = $wpdb->prepare(
        "SELECT COUNT(DISTINCT p.ID)
         FROM {$wpdb->posts} p
         LEFT JOIN {$wpdb->term_relationships} tr ON p.ID = tr.object_id
         LEFT JOIN {$wpdb->term_taxonomy} tt ON tr.term_taxonomy_id = tt.term_taxonomy_id AND tt.taxonomy = 'ep_event_town'
         LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_ep_event_town'
         WHERE p.post_type = 'ep_event'
           AND p.post_status IN ('publish', 'pending', 'draft')
           AND (tt.term_id = %d OR (%s <> '' AND pm.meta_value = %s))",
        $term_id,
        $slug,
        $slug
    );

    return intval($wpdb->get_var($sql));
}

/**
 * Retrieve dynamic towns from ep_event_town taxonomy.
 *
 * @param array $args
 * @return array<int, object>
 */
function eventpass_get_towns(array $args = []): array {
    if (!taxonomy_exists('ep_event_town')) {
        return [];
    }
    eventpass_maybe_migrate_towns();

    $defaults = [
        'status'  => '',
        'search'  => '',
        'orderby' => 'name',
        'order'   => 'ASC',
    ];
    $parsed = wp_parse_args($args, $defaults);

    $terms = get_terms([
        'taxonomy'   => 'ep_event_town',
        'hide_empty' => false,
        'orderby'    => $parsed['orderby'],
        'order'      => $parsed['order'],
    ]);

    if (is_wp_error($terms) || empty($terms)) {
        return [];
    }

    $search_needle = strtolower(trim((string) $parsed['search']));
    $towns = [];

    foreach ($terms as $term) {
        $status = get_term_meta($term->term_id, '_ep_town_status', true) ?: TownStatus::APPROVED;
        if ($parsed['status'] !== '' && $status !== $parsed['status']) {
            continue;
        }

        $region       = (string) get_term_meta($term->term_id, '_ep_town_region', true);
        $display_name = $region !== '' ? "{$term->name} ({$region})" : $term->name;

        if ($search_needle !== '') {
            $haystack = strtolower($term->name . ' ' . $region . ' ' . $term->slug);
            if (strpos($haystack, $search_needle) === false) {
                continue;
            }
        }

        $sub_uid  = intval(get_term_meta($term->term_id, '_ep_town_submitted_by', true));
        $sub_user = $sub_uid > 0 ? get_userdata($sub_uid) : null;

        $towns[] = (object) [
            'term_id'           => intval($term->term_id),
            'name'              => $term->name,
            'slug'              => $term->slug,
            'region'            => $region,
            'display_name'      => $display_name,
            'status'            => $status,
            'status_label'      => TownStatus::label($status),
            'submitted_by'      => $sub_uid,
            'submitted_by_name' => $sub_user ? ($sub_user->display_name ?: $sub_user->user_login) : 'Platform Default',
            'count'             => eventpass_get_town_events_count(intval($term->term_id), $term->slug),
        ];
    }

    return $towns;
}

/**
 * Assign an event's town (syncs _ep_event_town meta and ep_event_town taxonomy term).
 */
function eventpass_assign_event_town(int $event_id, string $town_slug_or_name): void {
    $clean = sanitize_text_field(trim($town_slug_or_name));
    if ($clean === '') {
        return;
    }
    $term = eventpass_find_town_term($clean);
    if ($term instanceof WP_Term) {
        update_post_meta($event_id, '_ep_event_town', $term->slug);
        $region = get_term_meta($term->term_id, '_ep_town_region', true);
        update_post_meta($event_id, '_ep_event_town_label', $region !== '' ? "{$term->name} ({$region})" : $term->name);
        wp_set_object_terms($event_id, intval($term->term_id), 'ep_event_town', false);
    } else {
        update_post_meta($event_id, '_ep_event_town', sanitize_title($clean));
        update_post_meta($event_id, '_ep_event_town_label', ucwords(str_replace('-', ' ', $clean)));
    }
}

/**
 * Resolve a town slug/name to a clean user-friendly display label.
 */
function eventpass_get_town_display_name(?string $town_value, int $event_id = 0): string {
    $val = trim((string) $town_value);
    if ($val === '' && $event_id > 0) {
        $terms = get_the_terms($event_id, 'ep_event_town');
        if (!empty($terms) && !is_wp_error($terms)) {
            $t = $terms[0];
            $r = get_term_meta($t->term_id, '_ep_town_region', true);
            return $r !== '' ? "{$t->name} ({$r})" : $t->name;
        }
        $val = (string) get_post_meta($event_id, '_ep_event_town', true);
    }

    if ($val === '') {
        return 'Windhoek (Khomas)';
    }

    $term = eventpass_find_town_term($val);
    if ($term instanceof WP_Term) {
        $region = get_term_meta($term->term_id, '_ep_town_region', true);
        return $region !== '' ? "{$term->name} ({$region})" : $term->name;
    }

    if ($event_id > 0) {
        $backup = get_post_meta($event_id, '_ep_event_town_label', true);
        if (!empty($backup)) {
            return (string) $backup;
        }
    }

    return ucwords(str_replace('-', ' ', $val));
}

/**
 * Register REST endpoint for Organiser & Admin town submissions.
 */
function eventpass_register_town_rest_routes() {
    register_rest_route('eventpass/v1', '/towns/submit', [
        'methods'             => 'POST',
        'callback'            => 'eventpass_rest_submit_town',
        'permission_callback' => function () {
            if (!is_user_logged_in()) {
                return new WP_Error('rest_forbidden', __('Authentication required.', 'eventpass-core'), ['status' => 401]);
            }
            $u = wp_get_current_user();
            if (user_can($u, 'manage_options') || user_can($u, 'edit_ep_events') || in_array('event_organiser', (array) $u->roles, true)) {
                return true;
            }
            return new WP_Error('rest_forbidden', __('Only organisers or administrators can submit towns.', 'eventpass-core'), ['status' => 403]);
        },
    ]);
}
add_action('rest_api_init', 'eventpass_register_town_rest_routes');

function eventpass_rest_submit_town(WP_REST_Request $request) {
    $name   = sanitize_text_field((string) $request->get_param('name'));
    $region = sanitize_text_field((string) $request->get_param('region'));
    $uid    = get_current_user_id();

    // Organisers CANNOT self-approve; only manage_options admins get immediate approval
    $is_admin = current_user_can('manage_options');
    $res = eventpass_create_or_submit_town($name, $region, $uid, $is_admin);
    if (is_wp_error($res)) {
        $err_code = $res->get_error_code();
        $err_data = $res->get_error_data();
        return new WP_REST_Response([
            'success'       => false,
            'code'          => $err_code,
            'message'       => $res->get_error_message(),
            'existing_town' => is_array($err_data) ? $err_data : null,
        ], $err_code === 'duplicate_town' ? 409 : 400);
    }

    return new WP_REST_Response([
        'success' => true,
        'town'    => $res,
        'message' => $res['status'] === TownStatus::APPROVED
            ? sprintf(__('Town "%s" added and approved.', 'eventpass-core'), $res['display_name'])
            : sprintf(__('Town "%s" submitted for Admin approval.', 'eventpass-core'), $res['display_name']),
    ], 201);
}
