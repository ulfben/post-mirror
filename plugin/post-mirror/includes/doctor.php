<?php

/**
 * Site Health tests and debug information for Post Mirror.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Site Health reads the plugin's own queue tables for diagnostics.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from pmir_table(); no user input is interpolated.

/** Site Health test definitions. */
function pmir_site_status_tests($tests)
{
    $tests['direct']['pmir_organization'] = [
        'label' => __('Post Mirror: LinkedIn organisation', 'post-mirror'),
        'test' => 'pmir_site_health_organization',
    ];
    $tests['direct']['pmir_author'] = [
        'label' => __('Post Mirror: post author', 'post-mirror'),
        'test' => 'pmir_site_health_author',
    ];
    $tests['direct']['pmir_category'] = [
        'label' => __('Post Mirror: category', 'post-mirror'),
        'test' => 'pmir_site_health_category',
    ];
    $tests['direct']['pmir_tag'] = [
        'label' => __('Post Mirror: tag', 'post-mirror'),
        'test' => 'pmir_site_health_tag',
    ];
    $tests['direct']['pmir_token'] = [
        'label' => __('Post Mirror: Make token', 'post-mirror'),
        'test' => 'pmir_site_health_token',
    ];
    $tests['direct']['pmir_uploads'] = [
        'label' => __('Post Mirror: uploads writable', 'post-mirror'),
        'test' => 'pmir_site_health_uploads',
    ];
    $tests['direct']['pmir_tables'] = [
        'label' => __('Post Mirror: queue tables', 'post-mirror'),
        'test' => 'pmir_site_health_tables',
    ];
    $tests['direct']['pmir_curl'] = [
        'label' => __('Post Mirror: cURL available', 'post-mirror'),
        'test' => 'pmir_site_health_curl',
    ];
    $tests['direct']['pmir_reachability'] = [
        'label' => __('Post Mirror: the site can reach itself', 'post-mirror'),
        'test' => 'pmir_site_health_reachability',
    ];
    $tests['direct']['pmir_cron'] = [
        'label' => __('Post Mirror: WP-Cron running', 'post-mirror'),
        'test' => 'pmir_site_health_cron',
    ];
    $tests['direct']['pmir_last_contact'] = [
        'label' => __('Post Mirror: last contact from Make', 'post-mirror'),
        'test' => 'pmir_site_health_last_contact',
    ];
    return $tests;
}

/** Build one Site Health result. */
function pmir_site_health_result($label, $status, $description, $actions = [], $test = '')
{
    $colors = ['good' => 'green', 'recommended' => 'orange', 'critical' => 'red'];
    return [
        'label' => $label,
        'status' => $status,
        'badge' => [
            'label' => __('Post Mirror', 'post-mirror'),
            'color' => $colors[$status] ?? 'gray',
        ],
        'description' => '<p>' . esc_html($description) . '</p>',
        'actions' => implode('', $actions),
        'test' => (string) $test,
    ];
}

/** A link back to the Post Mirror settings page, for Site Health actions. */
function pmir_site_health_settings_action()
{
    return sprintf(
        '<p><a href="%s">%s</a></p>',
        esc_url(pmir_admin_url()),
        esc_html__('Open Post Mirror settings', 'post-mirror'),
    );
}

function pmir_site_health_organization()
{
    $organization = pmir_normalize_organization(get_option('pmir_organization'));
    if ($organization === null) {
        return pmir_site_health_result(
            __('Post Mirror has no LinkedIn organisation', 'post-mirror'),
            'critical',
            __('Set the LinkedIn organisation in Settings > Post Mirror before importing posts.', 'post-mirror'),
            [pmir_site_health_settings_action()],
            'pmir_organization',
        );
    }
    return pmir_site_health_result(
        __('Post Mirror knows its LinkedIn organisation', 'post-mirror'),
        'good',
        sprintf(
            /* translators: %s: LinkedIn organisation URN. */
            __('The configured organisation is %s.', 'post-mirror'),
            $organization,
        ),
        [],
        'pmir_organization',
    );
}

function pmir_site_health_author()
{
    $author = (int) get_option('pmir_author', 0);
    $user = $author > 0 ? get_userdata($author) : false;
    if (!$user) {
        return pmir_site_health_result(
            __('Post Mirror has no post author', 'post-mirror'),
            'critical',
            __('Choose an existing WordPress user as the author in Settings > Post Mirror.', 'post-mirror'),
            [pmir_site_health_settings_action()],
            'pmir_author',
        );
    }
    return pmir_site_health_result(
        __('Post Mirror has a post author', 'post-mirror'),
        'good',
        sprintf(
            /* translators: %s: WordPress user display name. */
            __('Imported posts are saved under %s.', 'post-mirror'),
            $user->display_name,
        ),
        [],
        'pmir_author',
    );
}

function pmir_site_health_category()
{
    $category = (int) get_option('pmir_category', 0);
    if ($category <= 0) {
        return pmir_site_health_result(
            __('No category is configured', 'post-mirror'),
            'good',
            __('The category is optional, and none is set.', 'post-mirror'),
            [],
            'pmir_category',
        );
    }
    $term = get_term($category, 'category');
    if (!$term instanceof WP_Term) {
        return pmir_site_health_result(
            __('The configured category no longer exists', 'post-mirror'),
            'critical',
            __('Imported posts cannot be given the configured category. Choose another one or none in Settings > Post Mirror.', 'post-mirror'),
            [pmir_site_health_settings_action()],
            'pmir_category',
        );
    }
    return pmir_site_health_result(
        __('The configured category exists', 'post-mirror'),
        'good',
        sprintf(
            /* translators: %s: category name. */
            __('Imported posts are given the category %s.', 'post-mirror'),
            $term->name,
        ),
        [],
        'pmir_category',
    );
}

function pmir_site_health_tag()
{
    $tag = (int) get_option('pmir_tag', 0);
    if ($tag <= 0) {
        return pmir_site_health_result(
            __('No tag is configured', 'post-mirror'),
            'good',
            __('The tag is optional, and none is set.', 'post-mirror'),
            [],
            'pmir_tag',
        );
    }
    $term = get_term($tag, 'post_tag');
    if (!$term instanceof WP_Term) {
        return pmir_site_health_result(
            __('The configured tag no longer exists', 'post-mirror'),
            'critical',
            __('Imported posts cannot be given the configured tag. Choose another one or none in Settings > Post Mirror.', 'post-mirror'),
            [pmir_site_health_settings_action()],
            'pmir_tag',
        );
    }
    return pmir_site_health_result(
        __('The configured tag exists', 'post-mirror'),
        'good',
        sprintf(
            /* translators: %s: tag name. */
            __('Imported posts are given the tag %s.', 'post-mirror'),
            $term->name,
        ),
        [],
        'pmir_tag',
    );
}

function pmir_site_health_token()
{
    if ((string) get_option('pmir_token_hash') === '') {
        return pmir_site_health_result(
            __('No Make token is set', 'post-mirror'),
            'critical',
            __('Create a Make token in Settings > Post Mirror and paste it into Make.', 'post-mirror'),
            [pmir_site_health_settings_action()],
            'pmir_token',
        );
    }
    return pmir_site_health_result(
        __('A Make token is set', 'post-mirror'),
        'good',
        __('The plugin accepts requests carrying the current Make token.', 'post-mirror'),
        [],
        'pmir_token',
    );
}

function pmir_site_health_uploads()
{
    $uploads = wp_get_upload_dir();
    if (!empty($uploads['error']) || empty($uploads['basedir']) || !wp_is_writable($uploads['basedir'])) {
        return pmir_site_health_result(
            __('Post Mirror cannot write to the uploads directory', 'post-mirror'),
            'critical',
            __('Imported images need a writable uploads directory. Check the directory permissions.', 'post-mirror'),
            [],
            'pmir_uploads',
        );
    }
    return pmir_site_health_result(
        __('The uploads directory is writable', 'post-mirror'),
        'good',
        __('Imported images can be saved to the Media Library.', 'post-mirror'),
        [],
        'pmir_uploads',
    );
}

function pmir_site_health_tables()
{
    global $wpdb;
    $expected = ['jobs', 'images', 'links', 'seen_posts', 'requests'];
    $present = $wpdb->get_col('SHOW TABLES');
    $missing = [];
    foreach ($expected as $name) {
        if (!in_array(pmir_table($name), $present, true)) {
            $missing[] = $name;
        }
    }
    if ($missing) {
        return pmir_site_health_result(
            __('Post Mirror queue tables are missing', 'post-mirror'),
            'critical',
            sprintf(
                /* translators: %s: comma-separated table names. */
                __('Missing queue tables: %s. Deactivate and reactivate Post Mirror to create them.', 'post-mirror'),
                implode(', ', $missing),
            ),
            [],
            'pmir_tables',
        );
    }
    $version = (int) get_option('pmir_schema_version', 0);
    if ($version < PMIR_SCHEMA_VERSION) {
        return pmir_site_health_result(
            __('Post Mirror queue tables need an upgrade', 'post-mirror'),
            'recommended',
            sprintf(
                /* translators: 1: installed schema version, 2: expected schema version. */
                __('The queue schema is version %1$d; version %2$d is expected. Reload the site to upgrade it.', 'post-mirror'),
                $version,
                PMIR_SCHEMA_VERSION,
            ),
            [],
            'pmir_tables',
        );
    }
    return pmir_site_health_result(
        __('Post Mirror queue tables are present', 'post-mirror'),
        'good',
        sprintf(
            /* translators: %d: database schema version. */
            __('All five queue tables are present (schema version %d).', 'post-mirror'),
            $version,
        ),
        [],
        'pmir_tables',
    );
}

function pmir_site_health_curl()
{
    if (!function_exists('curl_init') || !function_exists('curl_version')) {
        return pmir_site_health_result(
            __('cURL is not available', 'post-mirror'),
            'critical',
            __('Shortened LinkedIn links cannot be resolved without cURL, and will stay shortened.', 'post-mirror'),
            [],
            'pmir_curl',
        );
    }
    $version = curl_version();
    return pmir_site_health_result(
        __('cURL is available', 'post-mirror'),
        'good',
        sprintf(
            /* translators: %s: cURL version. */
            __('Shortened LinkedIn links can be resolved through cURL %s.', 'post-mirror'),
            is_array($version) ? (string) ($version['version'] ?? '') : '',
        ),
        [],
        'pmir_curl',
    );
}

function pmir_site_health_reachability()
{
    $reachability = pmir_check_reachability();
    if (empty($reachability['ok'])) {
        return pmir_site_health_result(
            __('The site cannot reach itself', 'post-mirror'),
            'critical',
            (string) ($reachability['message'] ?? __('The site could not call its own status address.', 'post-mirror')),
            [pmir_site_health_settings_action()],
            'pmir_reachability',
        );
    }
    return pmir_site_health_result(
        __('The site can reach itself', 'post-mirror'),
        'good',
        (string) ($reachability['message'] ?? __('The site answered its own status address.', 'post-mirror')),
        [],
        'pmir_reachability',
    );
}

function pmir_site_health_cron()
{
    if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) {
        return pmir_site_health_result(
            __('WP-Cron is disabled', 'post-mirror'),
            'critical',
            __('Post Mirror uses WP-Cron as a safety net for lost worker requests. Remove DISABLE_WP_CRON or run a system cron that calls wp-cron.php.', 'post-mirror'),
            [],
            'pmir_cron',
        );
    }
    $next = wp_next_scheduled('pmir_tick');
    if (!$next) {
        return pmir_site_health_result(
            __('The Post Mirror WP-Cron event is not scheduled', 'post-mirror'),
            'critical',
            __('Deactivate and reactivate Post Mirror to schedule its every-minute safety net.', 'post-mirror'),
            [],
            'pmir_cron',
        );
    }
    if ($next < time() - 5 * 60) {
        return pmir_site_health_result(
            __('WP-Cron has not run recently', 'post-mirror'),
            'recommended',
            sprintf(
                /* translators: %s: date and time. */
                __('The Post Mirror event was due at %s. WP-Cron runs when the site receives traffic; check that the site gets visits or run a system cron.', 'post-mirror'),
                pmir_admin_time((int) $next),
            ),
            [],
            'pmir_cron',
        );
    }
    return pmir_site_health_result(
        __('WP-Cron is running', 'post-mirror'),
        'good',
        sprintf(
            /* translators: %s: date and time. */
            __('The Post Mirror WP-Cron event is scheduled; next due %s.', 'post-mirror'),
            pmir_admin_time((int) $next),
        ),
        [],
        'pmir_cron',
    );
}

function pmir_site_health_last_contact()
{
    $last_contact = (int) get_option('pmir_last_make_contact', 0);
    if ($last_contact <= 0) {
        return pmir_site_health_result(
            __('Make has not contacted the site yet', 'post-mirror'),
            'recommended',
            __('Connect Make to the Prepare address on the Post Mirror settings page and run a scenario once.', 'post-mirror'),
            [pmir_site_health_settings_action()],
            'pmir_last_contact',
        );
    }
    return pmir_site_health_result(
        __('Make has contacted the site', 'post-mirror'),
        'good',
        sprintf(
            /* translators: %s: date and time. */
            __('The last request from Make arrived %s.', 'post-mirror'),
            pmir_admin_time($last_contact),
        ),
        [],
        'pmir_last_contact',
    );
}

/** Add a Post Mirror section to Site Health's debug information. */
function pmir_debug_information($info)
{
    global $wpdb;
    $organization = pmir_normalize_organization(get_option('pmir_organization'));
    $author = (int) get_option('pmir_author', 0);
    $user = $author > 0 ? get_userdata($author) : false;
    $category = (int) get_option('pmir_category', 0);
    $category_term = $category > 0 ? get_term($category, 'category') : null;
    $tag = (int) get_option('pmir_tag', 0);
    $tag_term = $tag > 0 ? get_term($tag, 'post_tag') : null;
    $uploads = wp_get_upload_dir();
    $curl = function_exists('curl_version') ? curl_version() : [];
    $last_run = get_option('pmir_last_run', null);
    $counts = [];
    foreach ($wpdb->get_results("SELECT state, COUNT(*) AS n FROM {$wpdb->prefix}pmir_jobs GROUP BY state") as $row) {
        $counts[(string) $row->state] = (int) $row->n;
    }
    $fields = [
        'organisation' => [
            'label' => __('LinkedIn organisation', 'post-mirror'),
            'value' => $organization !== null ? $organization : __('Not set', 'post-mirror'),
        ],
        'author' => [
            'label' => __('Post author', 'post-mirror'),
            'value' => $user ? $user->display_name : __('Not set', 'post-mirror'),
        ],
        'category' => [
            'label' => __('Category', 'post-mirror'),
            'value' => $category_term instanceof WP_Term ? $category_term->name : __('None', 'post-mirror'),
        ],
        'tag' => [
            'label' => __('Tag', 'post-mirror'),
            'value' => $tag_term instanceof WP_Term ? $tag_term->name : __('None', 'post-mirror'),
        ],
        'token' => [
            'label' => __('Make token', 'post-mirror'),
            'value' => (string) get_option('pmir_token_hash') !== '' ? __('Set', 'post-mirror') : __('Not set', 'post-mirror'),
        ],
        'uploads' => [
            'label' => __('Uploads writable', 'post-mirror'),
            'value' => empty($uploads['error']) && !empty($uploads['basedir']) && wp_is_writable($uploads['basedir'])
                ? __('Yes', 'post-mirror') : __('No', 'post-mirror'),
        ],
        'schema' => [
            'label' => __('Queue schema version', 'post-mirror'),
            'value' => (string) (int) get_option('pmir_schema_version', 0),
        ],
        'queue' => [
            'label' => __('Queue counts', 'post-mirror'),
            'value' => $counts ? (string) wp_json_encode($counts) : __('Empty', 'post-mirror'),
        ],
        'curl' => [
            'label' => __('cURL', 'post-mirror'),
            'value' => is_array($curl) && !empty($curl['version']) ? (string) $curl['version'] : __('Not available', 'post-mirror'),
        ],
        'cron' => [
            'label' => __('WP-Cron event', 'post-mirror'),
            'value' => wp_next_scheduled('pmir_tick')
                ? pmir_admin_time((int) wp_next_scheduled('pmir_tick')) : __('Not scheduled', 'post-mirror'),
        ],
        'last_make' => [
            'label' => __('Last contact from Make', 'post-mirror'),
            'value' => (int) get_option('pmir_last_make_contact', 0) > 0
                ? pmir_admin_time((int) get_option('pmir_last_make_contact', 0)) : __('Never', 'post-mirror'),
        ],
        'last_run' => [
            'label' => __('Last worker run', 'post-mirror'),
            'value' => is_array($last_run) && !empty($last_run['at'])
                ? pmir_admin_time((int) $last_run['at']) : __('Never', 'post-mirror'),
        ],
    ];
    $info['post-mirror'] = [
        'label' => __('Post Mirror', 'post-mirror'),
        'show_count' => false,
        'fields' => $fields,
    ];
    return $info;
}
