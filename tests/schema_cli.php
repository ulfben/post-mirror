<?php

/**
 * Schema upgrades from the original and previous tables preserve stored jobs.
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

global $wpdb;
$real_prefix = $wpdb->prefix;
$test_prefix = 'pmirschema_';
$saved_version = get_option('pmir_schema_version', null);
$urn_col = 'varchar(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL';
$charset = $wpdb->get_charset_collate();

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

// Original proof-of-concept tables: no links, no seen posts, no ready_at.
$wpdb->prefix = $test_prefix;
pmir_schema_drop_tables($test_prefix);
$jobs = $test_prefix . 'pmir_jobs';
$images = $test_prefix . 'pmir_images';
$links = $test_prefix . 'pmir_links';
$seen = $test_prefix . 'pmir_seen_posts';
$requests = $test_prefix . 'pmir_requests';
$wpdb->query("CREATE TABLE $jobs (
    urn $urn_col, payload longtext, published_ms bigint NOT NULL,
    state varchar(20) NOT NULL DEFAULT 'pending', wp_id bigint, error text,
    attempts int NOT NULL DEFAULT 0, retry_at bigint NOT NULL DEFAULT 0,
    PRIMARY KEY (urn), KEY state (state, retry_at)
) $charset");
$wpdb->query("CREATE TABLE $images (
    post_urn $urn_col, position int NOT NULL, urn $urn_col, url text, expires bigint, alt text,
    attachment_id bigint, unavailable int NOT NULL DEFAULT 0,
    PRIMARY KEY (post_urn, position), KEY urn (urn)
) $charset");
$wpdb->insert($jobs, ['urn' => 'urn:li:share:7001', 'payload' => '{"id":"urn:li:share:7001"}', 'published_ms' => 1600000000000]);
delete_option('pmir_schema_version');
$upgrade_before = time();
pmir_maybe_upgrade_schema();
$upgrade_after = time();
pmir_check_same((int) get_option('pmir_schema_version'), PMIR_SCHEMA_VERSION, 'the POC upgrade stores the current schema version');
$columns = pmir_schema_columns($jobs);
pmir_check(in_array('links_ready', $columns, true), 'the POC upgrade adds links_ready');
pmir_check(in_array('links_spent_ms', $columns, true), 'the POC upgrade adds links_spent_ms');
pmir_check(in_array('links_started_ms', $columns, true), 'the POC upgrade adds links_started_ms');
pmir_check(in_array('ready_at', $columns, true), 'the POC upgrade adds ready_at');
pmir_check(in_array('last_progress', $columns, true), 'the POC upgrade adds last_progress');
pmir_check((bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($links))), 'the POC upgrade creates the links table');
pmir_check((bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($seen))), 'the POC upgrade creates the seen_posts table');
pmir_check((bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($requests))), 'the POC upgrade creates the requests table');
$legacy = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:7001'");
pmir_check($legacy !== null, 'the POC upgrade keeps the stored job');
pmir_check_same((string) $legacy->payload, '{"id":"urn:li:share:7001"}', 'the stored payload is unchanged');
pmir_check_same((int) $legacy->links_ready, 0, 'the stored job gets the default links_ready');
pmir_check_same((int) $legacy->ready_at, 0, 'the stored job gets the default ready_at');
pmir_check_same((int) $legacy->links_spent_ms, 0, 'the stored job gets the default links_spent_ms');
pmir_check_same((int) $legacy->links_started_ms, 0, 'the stored job gets the default links_started_ms');
pmir_check((int) $legacy->last_progress >= $upgrade_before && (int) $legacy->last_progress <= $upgrade_after, 'the stored job gets the upgrade time as its first progress');

// Schema version 2 tables: links and seen posts exist, jobs lack ready_at.
pmir_schema_drop_tables($test_prefix);
$wpdb->query("CREATE TABLE $jobs (
    urn $urn_col, payload longtext, published_ms bigint NOT NULL,
    state varchar(20) NOT NULL DEFAULT 'pending', wp_id bigint, error text,
    attempts int NOT NULL DEFAULT 0, retry_at bigint NOT NULL DEFAULT 0,
    links_ready tinyint NOT NULL DEFAULT 0, links_deadline bigint NOT NULL DEFAULT 0,
    PRIMARY KEY (urn), KEY state (state, retry_at)
) $charset");
$wpdb->query("CREATE TABLE $images (
    post_urn $urn_col, position int NOT NULL, urn $urn_col, url text, expires bigint, alt text,
    attachment_id bigint, unavailable int NOT NULL DEFAULT 0,
    PRIMARY KEY (post_urn, position), KEY urn (urn)
) $charset");
$wpdb->insert($jobs, ['urn' => 'urn:li:share:7002', 'payload' => '{"id":"urn:li:share:7002"}', 'published_ms' => 1600000000001, 'links_ready' => 1]);
update_option('pmir_schema_version', 2, false);
pmir_maybe_upgrade_schema();
pmir_check_same((int) get_option('pmir_schema_version'), PMIR_SCHEMA_VERSION, 'the version 2 upgrade stores the current schema version');
$columns_v2 = pmir_schema_columns($jobs);
pmir_check(in_array('ready_at', $columns_v2, true), 'the version 2 upgrade adds ready_at');
pmir_check(in_array('links_spent_ms', $columns_v2, true), 'the version 2 upgrade adds links_spent_ms');
pmir_check(in_array('links_started_ms', $columns_v2, true), 'the version 2 upgrade adds links_started_ms');
$previous = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:7002'");
pmir_check($previous !== null && (int) $previous->links_ready === 1, 'the version 2 upgrade keeps the stored job');
pmir_check_same((int) $previous->ready_at, 0, 'the version 2 job gets the default ready_at');
pmir_check((int) $previous->last_progress > 0, 'the version 2 job gets a progress time');

// Schema version 3 tables: links_deadline existed instead of lookup-time columns.
pmir_schema_drop_tables($test_prefix);
$wpdb->query("CREATE TABLE $jobs (
    urn $urn_col, payload longtext, published_ms bigint NOT NULL,
    state varchar(20) NOT NULL DEFAULT 'pending', wp_id bigint, error text,
    attempts int NOT NULL DEFAULT 0, retry_at bigint NOT NULL DEFAULT 0,
    links_ready tinyint NOT NULL DEFAULT 0, links_deadline bigint NOT NULL DEFAULT 0,
    ready_at bigint NOT NULL DEFAULT 0,
    PRIMARY KEY (urn), KEY state (state, retry_at)
) $charset");
$wpdb->query("CREATE TABLE $images (
    post_urn $urn_col, position int NOT NULL, urn $urn_col, url text, expires bigint, alt text,
    attachment_id bigint, unavailable int NOT NULL DEFAULT 0,
    PRIMARY KEY (post_urn, position), KEY urn (urn)
) $charset");
$wpdb->insert($jobs, ['urn' => 'urn:li:share:7003', 'payload' => '{"id":"urn:li:share:7003"}', 'published_ms' => 1600000000002, 'links_ready' => 1, 'links_deadline' => 123456]);
update_option('pmir_schema_version', 3, false);
pmir_maybe_upgrade_schema();
pmir_check_same((int) get_option('pmir_schema_version'), PMIR_SCHEMA_VERSION, 'the version 3 upgrade stores the current schema version');
$columns_v3 = pmir_schema_columns($jobs);
pmir_check(in_array('links_spent_ms', $columns_v3, true), 'the version 3 upgrade adds links_spent_ms');
pmir_check(in_array('links_started_ms', $columns_v3, true), 'the version 3 upgrade adds links_started_ms');
$v3_job = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:7003'");
pmir_check($v3_job !== null && (int) $v3_job->links_ready === 1, 'the version 3 upgrade keeps the stored job');
pmir_check_same((int) $v3_job->links_spent_ms, 0, 'the version 3 job gets the default links_spent_ms');
pmir_check_same((int) $v3_job->links_started_ms, 0, 'the version 3 job gets the default links_started_ms');
pmir_check((int) $v3_job->last_progress > 0, 'the version 3 job gets a progress time');

// Schema version 5 tables (the previous release): last_progress does not exist yet.
pmir_schema_drop_tables($test_prefix);
$wpdb->query("CREATE TABLE $jobs (
    urn $urn_col, payload longtext, published_ms bigint NOT NULL,
    state varchar(20) NOT NULL DEFAULT 'pending', wp_id bigint, error text,
    attempts int NOT NULL DEFAULT 0, retry_at bigint NOT NULL DEFAULT 0,
    links_ready tinyint NOT NULL DEFAULT 0, links_spent_ms bigint NOT NULL DEFAULT 0,
    links_started_ms bigint NOT NULL DEFAULT 0, ready_at bigint NOT NULL DEFAULT 0,
    PRIMARY KEY (urn), KEY state (state, retry_at)
) $charset");
$wpdb->insert($jobs, ['urn' => 'urn:li:share:7005', 'payload' => '{"id":"urn:li:share:7005"}', 'published_ms' => 1600000000003, 'state' => 'pending', 'links_ready' => 1]);
$wpdb->insert($jobs, ['urn' => 'urn:li:share:7006', 'payload' => '{"id":"urn:li:share:7006"}', 'published_ms' => 1600000000004, 'state' => 'failed', 'attempts' => 5, 'error' => 'boom']);
$wpdb->insert($jobs, ['urn' => 'urn:li:share:7007', 'payload' => null, 'published_ms' => 1600000000005, 'state' => 'imported', 'wp_id' => 123]);
update_option('pmir_schema_version', 5, false);
$upgrade_before = time();
pmir_maybe_upgrade_schema();
$upgrade_after = time();
pmir_check_same((int) get_option('pmir_schema_version'), PMIR_SCHEMA_VERSION, 'the version 5 upgrade stores the current schema version');
$columns_v5 = pmir_schema_columns($jobs);
pmir_check(in_array('last_progress', $columns_v5, true), 'the version 5 upgrade adds last_progress');
$v5_pending = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:7005'");
$v5_failed = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:7006'");
$v5_imported = $wpdb->get_row("SELECT * FROM $jobs WHERE urn = 'urn:li:share:7007'");
pmir_check($v5_pending !== null && $v5_pending->state === 'pending' && (int) $v5_pending->links_ready === 1, 'the version 5 upgrade keeps and preserves the pending job');
pmir_check($v5_failed !== null && $v5_failed->state === 'failed' && (int) $v5_failed->attempts === 5 && $v5_failed->error === 'boom', 'the version 5 upgrade keeps the failed job');
pmir_check($v5_imported !== null && $v5_imported->state === 'imported' && (int) $v5_imported->wp_id === 123, 'the version 5 upgrade keeps the imported job');
foreach ([$v5_pending, $v5_failed, $v5_imported] as $row) {
    pmir_check((int) $row->last_progress >= $upgrade_before && (int) $row->last_progress <= $upgrade_after, 'every version 5 job gets the upgrade time as its progress');
}

// Schema version 6 tables (the previous release): requests have no requested_by yet.
pmir_schema_drop_tables($test_prefix);
$wpdb->query("CREATE TABLE $jobs (
    urn $urn_col, payload longtext, published_ms bigint NOT NULL,
    state varchar(20) NOT NULL DEFAULT 'pending', wp_id bigint, error text,
    attempts int NOT NULL DEFAULT 0, retry_at bigint NOT NULL DEFAULT 0,
    links_ready tinyint NOT NULL DEFAULT 0, links_spent_ms bigint NOT NULL DEFAULT 0,
    links_started_ms bigint NOT NULL DEFAULT 0, ready_at bigint NOT NULL DEFAULT 0,
    last_progress bigint NOT NULL DEFAULT 0,
    PRIMARY KEY (urn), KEY state (state, retry_at)
) $charset");
$wpdb->query("CREATE TABLE $requests (
    urn $urn_col, requested_at bigint NOT NULL,
    PRIMARY KEY (urn), KEY waiting (requested_at, urn)
) $charset");
$wpdb->insert($jobs, ['urn' => 'urn:li:share:7005', 'payload' => '{"id":"urn:li:share:7005"}', 'published_ms' => 1600000000003, 'state' => 'pending', 'links_ready' => 1]);
$wpdb->insert($requests, ['urn' => 'urn:li:share:7008', 'requested_at' => 1700000000]);
$wpdb->insert($requests, ['urn' => 'urn:li:share:7009', 'requested_at' => 1700000001]);
update_option('pmir_schema_version', 6, false);
pmir_maybe_upgrade_schema();
pmir_check_same((int) get_option('pmir_schema_version'), PMIR_SCHEMA_VERSION, 'the version 6 upgrade stores the current schema version');
$columns_v6 = pmir_schema_columns($requests);
pmir_check(in_array('requested_by', $columns_v6, true), 'the version 6 upgrade adds requested_by to requests');
pmir_check(in_array('attempts', $columns_v6, true), 'the version 6 upgrade adds attempts to requests');
$v6_first = $wpdb->get_row("SELECT * FROM $requests WHERE urn = 'urn:li:share:7008'");
$v6_second = $wpdb->get_row("SELECT * FROM $requests WHERE urn = 'urn:li:share:7009'");
pmir_check($v6_first !== null && (int) $v6_first->requested_at === 1700000000, 'the version 6 upgrade keeps the first waiting request');
pmir_check($v6_second !== null && (int) $v6_second->requested_at === 1700000001, 'the version 6 upgrade keeps the second waiting request');
pmir_check_same((string) $v6_first->requested_by, 'person', 'an old waiting request belongs to a person');
pmir_check_same((string) $v6_second->requested_by, 'person', 'every old waiting request belongs to a person');

// A second run is harmless.
pmir_maybe_upgrade_schema();
pmir_check((bool) $wpdb->get_row("SELECT 1 FROM $jobs WHERE urn = 'urn:li:share:7005'"), 'a repeated upgrade is harmless');

$wpdb->prefix = $real_prefix;
pmir_schema_drop_tables($test_prefix);
echo json_encode(['ok' => true, 'checks' => $GLOBALS['pmir_checks']]), "\n";
