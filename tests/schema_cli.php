<?php

/**
 * Schema install and upgrade checks.
 * Run with `wp eval-file /tests/schema_cli.php`.
 */

$GLOBALS['pmir_checks'] = 0;
function pmir_check($condition, $message)
{
    $GLOBALS['pmir_checks']++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}
function pmir_check_same($actual, $expected, $message)
{
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL: $message\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
        exit(1);
    }
    pmir_check(true, $message);
}
function pmir_schema_columns($table)
{
    global $wpdb;
    return $wpdb->get_col("SHOW COLUMNS FROM $table");
}
function pmir_schema_drop_tables($prefix)
{
    global $wpdb;
    foreach (['jobs', 'images', 'links', 'seen_posts', 'requests'] as $name) {
        $table = $prefix . 'pmir_' . $name;
        $wpdb->query("DROP TABLE IF EXISTS $table");
    }
}
function pmir_schema_create_v7_tables($prefix)
{
    global $wpdb;
    $urn = 'varchar(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL';
    $charset = $wpdb->get_charset_collate();
    $jobs = $prefix . 'pmir_jobs';
    $images = $prefix . 'pmir_images';
    $links = $prefix . 'pmir_links';
    $seen = $prefix . 'pmir_seen_posts';
    $requests = $prefix . 'pmir_requests';
    $wpdb->query("CREATE TABLE $jobs (
        urn $urn,
        payload longtext,
        published_ms bigint NOT NULL,
        state varchar(20) NOT NULL DEFAULT 'pending',
        wp_id bigint,
        error text,
        attempts int NOT NULL DEFAULT 0,
        retry_at bigint NOT NULL DEFAULT 0,
        last_progress bigint NOT NULL DEFAULT 0,
        links_ready tinyint NOT NULL DEFAULT 0,
        links_spent_ms bigint NOT NULL DEFAULT 0,
        links_started_ms bigint NOT NULL DEFAULT 0,
        ready_at bigint NOT NULL DEFAULT 0,
        PRIMARY KEY  (urn),
        KEY state (state, retry_at)
    ) $charset");
    $wpdb->query("CREATE TABLE $images (
        post_urn $urn,
        position int NOT NULL,
        urn $urn,
        url text,
        expires bigint,
        alt text,
        attachment_id bigint,
        unavailable int NOT NULL DEFAULT 0,
        PRIMARY KEY  (post_urn, position),
        KEY urn (urn)
    ) $charset");
    $wpdb->query("CREATE TABLE $links (
        post_urn $urn,
        position int NOT NULL,
        url text NOT NULL,
        destination text,
        label text,
        resolved tinyint NOT NULL DEFAULT 0,
        PRIMARY KEY  (post_urn, position),
        KEY pending (post_urn, resolved)
    ) $charset");
    $wpdb->query("CREATE TABLE $seen (
        urn $urn,
        outcome varchar(20) NOT NULL,
        reason text NOT NULL,
        first_seen bigint NOT NULL,
        last_seen bigint NOT NULL,
        seen int NOT NULL DEFAULT 1,
        PRIMARY KEY  (urn),
        KEY outcome (outcome)
    ) $charset");
    $wpdb->query("CREATE TABLE $requests (
        urn $urn,
        requested_at bigint NOT NULL,
        requested_by varchar(20) NOT NULL DEFAULT 'person',
        attempts int NOT NULL DEFAULT 0,
        PRIMARY KEY  (urn),
        KEY waiting (requested_at, urn)
    ) $charset");
    $wpdb->insert($jobs, ['urn' => 'urn:li:share:7101', 'payload' => '{"id":"urn:li:share:7101"}', 'published_ms' => 1, 'state' => 'pending', 'links_ready' => 1]);
    $wpdb->insert($jobs, ['urn' => 'urn:li:share:7102', 'payload' => '{"id":"urn:li:share:7102"}', 'published_ms' => 2, 'state' => 'failed', 'attempts' => 4, 'error' => 'boom']);
    $wpdb->insert($jobs, ['urn' => 'urn:li:share:7103', 'payload' => null, 'published_ms' => 3, 'state' => 'imported', 'wp_id' => 42]);
    $wpdb->insert($images, ['post_urn' => 'urn:li:share:7101', 'position' => 1, 'urn' => 'urn:li:image:7101', 'url' => 'https://example.org/image.jpg']);
    $wpdb->insert($links, ['post_urn' => 'urn:li:share:7101', 'position' => 1, 'url' => 'https://example.org/link']);
    $wpdb->insert($seen, ['urn' => 'urn:li:share:7201', 'outcome' => 'skipped', 'reason' => 'short', 'first_seen' => 10, 'last_seen' => 20]);
    $wpdb->insert($requests, ['urn' => 'urn:li:share:7301', 'requested_at' => 1700000000]);
}
function pmir_schema_check_rows($prefix, $label)
{
    global $wpdb;
    $jobs = $prefix . 'pmir_jobs';
    $pending = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:7101'");
    $failed = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:7102'");
    $imported = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:7103'");
    pmir_check($pending !== null && $pending->state === 'pending', "$label: the pending job is kept");
    pmir_check($failed !== null && $failed->state === 'failed' && (int) $failed->attempts === 4 && $failed->error === 'boom', "$label: the failed job is kept");
    pmir_check($imported !== null && $imported->state === 'imported' && (int) $imported->wp_id === 42, "$label: the imported job is kept");
    pmir_check((bool) $wpdb->get_row("SELECT 1 FROM {$prefix}pmir_images WHERE post_urn = 'urn:li:share:7101'"), "$label: the image row is kept");
    pmir_check((bool) $wpdb->get_row("SELECT 1 FROM {$prefix}pmir_links WHERE post_urn = 'urn:li:share:7101'"), "$label: the link row is kept");
    pmir_check((bool) $wpdb->get_row("SELECT 1 FROM {$prefix}pmir_seen_posts WHERE urn = 'urn:li:share:7201'"), "$label: the seen row is kept");
    pmir_check((bool) $wpdb->get_row("SELECT 1 FROM {$prefix}pmir_requests WHERE urn = 'urn:li:share:7301'"), "$label: the request row is kept");
}

global $wpdb;
$real_prefix = $wpdb->prefix;
$test_prefix = 'pmirschema_';
$saved_version = get_option('pmir_schema_version', null);

register_shutdown_function(function () use ($real_prefix, $test_prefix, $saved_version) {
    global $wpdb;
    pmir_schema_drop_tables($test_prefix);
    $wpdb->prefix = $real_prefix;
    if ($saved_version === null) {
        delete_option('pmir_schema_version');
    } else {
        update_option('pmir_schema_version', $saved_version);
    }
});

// A fresh install creates all five tables and saves the version.
$wpdb->prefix = $test_prefix;
pmir_schema_drop_tables($test_prefix);
delete_option('pmir_schema_version');
pmir_install_schema();
pmir_check_same((int) get_option('pmir_schema_version'), PMIR_SCHEMA_VERSION, 'installing the schema stores the current schema version');
foreach (['jobs', 'images', 'links', 'seen_posts', 'requests'] as $name) {
    $table = $test_prefix . 'pmir_' . $name;
    pmir_check(
        (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))),
        "installing the schema creates the $name table",
    );
}
$job_columns = pmir_schema_columns($test_prefix . 'pmir_jobs');
foreach (['urn', 'payload', 'published_ms', 'state', 'wp_id', 'error', 'attempts', 'retry_at', 'last_progress', 'links_spent_ms', 'links_started_ms'] as $column) {
    pmir_check(in_array($column, $job_columns, true), "the jobs table has the $column column");
}
foreach (['links_ready', 'ready_at'] as $column) {
    pmir_check(!in_array($column, $job_columns, true), "the jobs table no longer has the $column column");
}
$request_columns = pmir_schema_columns($test_prefix . 'pmir_requests');
foreach (['urn', 'requested_at', 'requested_by', 'attempts'] as $column) {
    pmir_check(in_array($column, $request_columns, true), "the requests table has the $column column");
}

// Version 7 tables from main upgrade to the current version and keep their rows.
pmir_schema_drop_tables($test_prefix);
pmir_schema_create_v7_tables($test_prefix);
update_option('pmir_schema_version', 7, false);
pmir_maybe_upgrade_schema();
pmir_check_same((int) get_option('pmir_schema_version'), PMIR_SCHEMA_VERSION, 'a version 7 upgrade stores the current schema version');
pmir_schema_check_rows($test_prefix, 'version 7 upgrade');

// One ALTER failing in each table keeps the old version until the next request.
$missing = [
    'jobs' => 'last_progress',
    'images' => 'unavailable',
    'links' => 'label',
    'seen_posts' => 'seen',
    'requests' => 'attempts',
];
foreach ($missing as $target => $column) {
    pmir_schema_drop_tables($test_prefix);
    pmir_schema_create_v7_tables($test_prefix);
    foreach ($missing as $table => $drop_column) {
        $wpdb->query("ALTER TABLE {$test_prefix}pmir_$table DROP COLUMN $drop_column");
    }
    update_option('pmir_schema_version', 7, false);
    $fail_table = $test_prefix . 'pmir_' . $target;
    $fail_filter = static function ($query) use ($fail_table) {
        return strpos($query, "ALTER TABLE $fail_table ") === 0 ? false : $query;
    };
    add_filter('query', $fail_filter);
    pmir_maybe_upgrade_schema();
    remove_filter('query', $fail_filter);
    pmir_check_same((int) get_option('pmir_schema_version'), 7, "$target: a failed ALTER does not save the new version");
    $columns = pmir_schema_columns($fail_table);
    pmir_check(!in_array($column, $columns, true), "$target: the failed column is still missing");
    pmir_maybe_upgrade_schema();
    pmir_check_same((int) get_option('pmir_schema_version'), PMIR_SCHEMA_VERSION, "$target: the next request finishes the upgrade");
    $columns = pmir_schema_columns($fail_table);
    pmir_check(in_array($column, $columns, true), "$target: the next request adds the missing column");
    pmir_schema_check_rows($test_prefix, "$target failure");
}

// A second run is harmless.
pmir_maybe_upgrade_schema();
pmir_check_same((int) get_option('pmir_schema_version'), PMIR_SCHEMA_VERSION, 'a repeated upgrade is harmless');

$wpdb->prefix = $real_prefix;
pmir_schema_drop_tables($test_prefix);
echo json_encode(['ok' => true, 'checks' => $GLOBALS['pmir_checks']]), "\n";
