<?php

/**
 * Site Health tests and debug information for Post Mirror.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Site Health reads the plugin's own queue tables for diagnostics.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from pmir_table(); no user input is interpolated.

/**
 * Site Health test definitions.
 *
 * @param mixed $tests
 * @return array<mixed>
 */
function pmir_site_status_tests(mixed $tests): array
{
    if (!is_array($tests)) {
        $tests = [];
    }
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
    $tests['direct']['pmir_links'] = [
        'label' => __('Post Mirror: link lookups', 'post-mirror'),
        'test' => 'pmir_site_health_links',
    ];
    $tests['direct']['pmir_https'] = [
        'label' => __('Post Mirror: HTTPS', 'post-mirror'),
        'test' => 'pmir_site_health_https',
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

/**
 * Build one Site Health result.
 *
 * @param list<string> $actions
 * @return array{label: string, status: string, badge: array{label: string, color: string}, description: string, actions: string, test: string}
 */
function pmir_site_health_result(string $label, string $status, string $description, array $actions = [], string $test = ''): array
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
function pmir_site_health_settings_action(): string
{
    return sprintf(
        '<p><a href="%s">%s</a></p>',
        esc_url(pmir_admin_url()),
        esc_html__('Open Post Mirror settings', 'post-mirror'),
    );
}

/** Whether the site is served over HTTP outside local development. */
function pmir_site_needs_https(): bool
{
    $home = (string) get_option('home');
    return stripos($home, 'http://') === 0 && wp_get_environment_type() !== 'local';
}

/** The HTTPS warning shared by Site Health and the settings page. */
function pmir_https_warning(): string
{
    return __('The site address uses HTTP, so the Make token can be read on the way. Switch the site to HTTPS.', 'post-mirror');
}

/** @return array<string, mixed> */
function pmir_site_health_organization(): array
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

/** @return array<string, mixed> */
function pmir_site_health_author(): array
{
    $author = (int) get_option('pmir_author', 0);
    $user = $author > 0 ? get_userdata($author) : false;
    if ($user === false) {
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

/** @return array<string, mixed> */
function pmir_site_health_category(): array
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

/** @return array<string, mixed> */
function pmir_site_health_tag(): array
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

/** @return array<string, mixed> */
function pmir_site_health_token(): array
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

/** The uploads directory, or null when WordPress reports an error or no usable base directory. */
function pmir_uploads_directory(): ?string
{
    $uploads = wp_get_upload_dir();
    // Other plugins can filter both values, so an empty string is possible.
    $basedir = trim((string) $uploads['basedir']);
    if ((string) $uploads['error'] !== '' || $basedir === '') {
        return null;
    }
    return $basedir;
}

/** @return array<string, mixed> */
function pmir_site_health_uploads(): array
{
    $basedir = pmir_uploads_directory();
    if ($basedir === null || !wp_is_writable($basedir)) {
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

/** @return array<string, mixed> */
function pmir_site_health_tables(): array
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
    if ($missing !== []) {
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

/** @return array<string, mixed> */
function pmir_site_health_links(): array
{
    if (!pmir_links_can_look_up()) {
        return pmir_site_health_result(
            __('Post Mirror cannot check link addresses', 'post-mirror'),
            'recommended',
            __('Update WordPress to turn link lookups on. This version cannot tell public addresses from internal ones, so shortened links are kept as they are written and page titles are not fetched.', 'post-mirror'),
            [],
            'pmir_links',
        );
    }
    return pmir_site_health_result(
        __('Post Mirror can check link addresses', 'post-mirror'),
        'good',
        __('Shortened LinkedIn links are expanded and page titles are looked up through WordPress, which refuses internal addresses.', 'post-mirror'),
        [],
        'pmir_links',
    );
}

/** @return array<string, mixed> */
function pmir_site_health_https(): array
{
    $is_http = stripos((string) get_option('home'), 'http://') === 0;
    if (pmir_site_needs_https()) {
        return pmir_site_health_result(
            __('The site uses HTTP', 'post-mirror'),
            'recommended',
            pmir_https_warning(),
            [],
            'pmir_https',
        );
    }
    if ($is_http && wp_get_environment_type() === 'local') {
        return pmir_site_health_result(
            __('The site is a local development site', 'post-mirror'),
            'good',
            __('Local development sites do not get the HTTPS warning.', 'post-mirror'),
            [],
            'pmir_https',
        );
    }
    return pmir_site_health_result(
        __('The site uses HTTPS', 'post-mirror'),
        'good',
        __('Make\'s requests arrive over HTTPS, so the Make token is encrypted on the way.', 'post-mirror'),
        [],
        'pmir_https',
    );
}

/** @return array<string, mixed> */
function pmir_site_health_cron(): array
{
    if (!pmir_db_lock_available()) {
        return pmir_site_health_result(
            __('The database does not support GET_LOCK', 'post-mirror'),
            'critical',
            __('GET_LOCK() returned no answer, so the Post Mirror worker cannot start and posts will not import. Ask the host to enable MySQL named locks or use a database that supports them.', 'post-mirror'),
            [],
            'pmir_cron',
        );
    }
    $next = wp_next_scheduled('pmir_tick');
    if ($next === false || $next === 0) {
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

/** @return array<string, mixed> */
function pmir_site_health_last_contact(): array
{
    global $wpdb;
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
    $pending = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->prefix}pmir_jobs WHERE state = %s",
        'pending',
    ));
    if ($pending > 0 && $last_contact <= time() - 48 * 60 * 60) {
        return pmir_site_health_result(
            __('Make has not contacted the site for more than 48 hours', 'post-mirror'),
            'recommended',
            sprintf(
                /* translators: 1: date and time, 2: number of posts. */
                __('The last request from Make arrived %1$s, more than 48 hours ago, and %2$d post(s) are still waiting. Check that Make\'s scenarios are switched on and can reach LinkedIn.', 'post-mirror'),
                pmir_admin_time($last_contact),
                $pending,
            ),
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

/**
 * Add a Post Mirror section to Site Health's debug information.
 *
 * @param mixed $info
 * @return array<mixed>
 */
function pmir_debug_information(mixed $info): array
{
    if (!is_array($info)) {
        $info = [];
    }
    $identity = pmir_debug_identity_fields();
    $last_run = get_option('pmir_last_run', null);
    $counts = pmir_debug_queue_counts();
    $fields = array_merge($identity, pmir_debug_connection_fields(), pmir_debug_activity_fields($counts, $last_run));
    $info['post-mirror'] = [
        'label' => __('Post Mirror', 'post-mirror'),
        'show_count' => false,
        'fields' => $fields,
    ];
    return $info;
}

/**
 * @return array<string, array{label: string, value: string}>
 */
function pmir_debug_identity_fields(): array
{
    $organization = pmir_normalize_organization(get_option('pmir_organization'));
    $author = (int) get_option('pmir_author', 0);
    $user = $author > 0 ? get_userdata($author) : false;
    $category = (int) get_option('pmir_category', 0);
    $category_term = $category > 0 ? get_term($category, 'category') : null;
    $tag = (int) get_option('pmir_tag', 0);
    $tag_term = $tag > 0 ? get_term($tag, 'post_tag') : null;
    return [
        'organisation' => [
            'label' => __('LinkedIn organisation', 'post-mirror'),
            'value' => $organization !== null ? $organization : __('Not set', 'post-mirror'),
        ],
        'author' => [
            'label' => __('Post author', 'post-mirror'),
            'value' => $user !== false ? $user->display_name : __('Not set', 'post-mirror'),
        ],
        'category' => [
            'label' => __('Category', 'post-mirror'),
            'value' => $category_term instanceof WP_Term ? $category_term->name : __('None', 'post-mirror'),
        ],
        'tag' => [
            'label' => __('Tag', 'post-mirror'),
            'value' => $tag_term instanceof WP_Term ? $tag_term->name : __('None', 'post-mirror'),
        ],
    ];
}

/**
 * @return array<string, array{label: string, value: string}>
 */
function pmir_debug_connection_fields(): array
{
    $uploads_dir = pmir_uploads_directory();
    return [
        'token' => [
            'label' => __('Make token', 'post-mirror'),
            'value' => (string) get_option('pmir_token_hash') !== '' ? __('Set', 'post-mirror') : __('Not set', 'post-mirror'),
        ],
        'uploads' => [
            'label' => __('Uploads writable', 'post-mirror'),
            'value' => $uploads_dir !== null && wp_is_writable($uploads_dir)
                ? __('Yes', 'post-mirror') : __('No', 'post-mirror'),
        ],
        'schema' => [
            'label' => __('Queue schema version', 'post-mirror'),
            'value' => (string) (int) get_option('pmir_schema_version', 0),
        ],
    ];
}

/**
 * @param array<string, int> $counts
 * @return array<string, array{label: string, value: string}>
 */
function pmir_debug_activity_fields(array $counts, mixed $last_run): array
{
    return [
        'queue' => [
            'label' => __('Queue counts', 'post-mirror'),
            'value' => $counts !== [] ? (string) wp_json_encode($counts) : __('Empty', 'post-mirror'),
        ],
        'cron' => [
            'label' => __('WP-Cron event', 'post-mirror'),
            'value' => ($next = wp_next_scheduled('pmir_tick')) !== false && $next !== 0
                ? pmir_admin_time((int) $next) : __('Not scheduled', 'post-mirror'),
        ],
        'last_make' => [
            'label' => __('Last contact from Make', 'post-mirror'),
            'value' => (int) get_option('pmir_last_make_contact', 0) > 0
                ? pmir_admin_time((int) get_option('pmir_last_make_contact', 0)) : __('Never', 'post-mirror'),
        ],
        'last_run' => [
            'label' => __('Last worker run', 'post-mirror'),
            'value' => is_array($last_run) && (int) ($last_run['at'] ?? 0) > 0
                ? pmir_admin_time((int) $last_run['at']) : __('Never', 'post-mirror'),
        ],
    ];
}

/** @return array<string, int> */
function pmir_debug_queue_counts(): array
{
    global $wpdb;
    $counts = [];
    foreach ($wpdb->get_results("SELECT state, COUNT(*) AS n FROM {$wpdb->prefix}pmir_jobs GROUP BY state") as $row) {
        $counts[(string) $row->state] = (int) $row->n;
    }
    return $counts;
}
