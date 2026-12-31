<?php

/**
 * The current queue schema is installed with all five tables.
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
foreach (['urn', 'payload', 'published_ms', 'state', 'wp_id', 'error', 'attempts', 'retry_at', 'last_progress', 'links_ready', 'links_spent_ms', 'links_started_ms', 'ready_at'] as $column) {
    pmir_check(in_array($column, $job_columns, true), "the jobs table has the $column column");
}
$request_columns = pmir_schema_columns($test_prefix . 'pmir_requests');
foreach (['urn', 'requested_at', 'requested_by', 'attempts'] as $column) {
    pmir_check(in_array($column, $request_columns, true), "the requests table has the $column column");
}

// A second run is harmless.
pmir_install_schema();
pmir_check_same((int) get_option('pmir_schema_version'), PMIR_SCHEMA_VERSION, 'installing the schema again is harmless');

$wpdb->prefix = $real_prefix;
pmir_schema_drop_tables($test_prefix);
echo json_encode(['ok' => true, 'checks' => $GLOBALS['pmir_checks']]), "\n";
