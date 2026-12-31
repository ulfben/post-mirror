<?php

/**
 * Database tables and their stored schema version.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- These helpers run the plugin's own queue writes and deciding reads.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain database error text, never printed as HTML.

const PMIR_SCHEMA_VERSION = 8;

/** A queue write or a deciding read failed at the database. */
class PmirDatabaseException extends RuntimeException {}

function pmir_table(string $name): string
{
    global $wpdb;
    return $wpdb->prefix . 'pmir_' . $name;
}

/** The database error a failed operation left behind, or a generic message when it left none. */
function pmir_db_exception(wpdb $wpdb): PmirDatabaseException
{
    $error = trim((string) $wpdb->last_error);
    return new PmirDatabaseException($error !== '' ? $error : __('The database did not complete the operation', 'post-mirror'));
}

/** Throw when the last database call failed, instead of treating its empty result as data. */
function pmir_db_check_read(wpdb $wpdb): void
{
    if (trim((string) $wpdb->last_error) !== '') {
        throw pmir_db_exception($wpdb);
    }
}

/**
 * @param list<mixed> $values
 */
function pmir_db_write(string $query, array $values = []): int
{
    global $wpdb;
    if ($values === []) {
        $result = $wpdb->query($query); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- A fixed statement such as a transaction keyword has no values.
    } else {
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The query template is prepared here with every caller-supplied value.
        $result = $wpdb->query((string) $wpdb->prepare($query, ...$values));
    }
    if ($result === false) {
        throw pmir_db_exception($wpdb);
    }
    return (int) $result;
}

/** @param array<string, mixed> $data */
function pmir_db_insert(string $table, array $data): int
{
    global $wpdb;
    $result = $wpdb->insert($table, $data);
    if ($result === false) {
        throw pmir_db_exception($wpdb);
    }
    return (int) $result;
}

/**
 * @param array<string, mixed> $data
 * @param array<string, mixed> $where
 */
function pmir_db_update(string $table, array $data, array $where): int
{
    global $wpdb;
    $result = $wpdb->update($table, $data, $where);
    if ($result === false) {
        throw pmir_db_exception($wpdb);
    }
    return (int) $result;
}

/** @param array<string, mixed> $where */
function pmir_db_delete(string $table, array $where): int
{
    global $wpdb;
    $result = $wpdb->delete($table, $where);
    if ($result === false) {
        throw pmir_db_exception($wpdb);
    }
    return (int) $result;
}

function pmir_db_begin(): void
{
    pmir_db_write('START TRANSACTION');
    pmir_db_allow_reconnect(false);
}

function pmir_db_commit(): void
{
    pmir_db_write('COMMIT');
    pmir_db_allow_reconnect(true);
}

/**
 * Whether $wpdb may replace a lost connection. The new one is outside the
 * transaction, so the rest of a batch would be saved without its beginning.
 * When it may not, WordPress ends the request with an error instead.
 */
function pmir_db_allow_reconnect(bool $allow): void
{
    global $wpdb;
    static $retries = null;
    $retries ??= $wpdb->reconnect_retries;
    $wpdb->reconnect_retries = $allow ? $retries : 0;
}

/** Roll back after a failed transaction without hiding the failure that ended it. */
function pmir_db_rollback(): void
{
    pmir_db_allow_reconnect(true);
    try {
        pmir_db_write('ROLLBACK');
    } catch (PmirDatabaseException $ignored) {
        // The original failure is the one worth reporting.
    }
}

/**
 * Read one deciding value; a database error is thrown, not returned as null.
 *
 * @param list<mixed> $values
 */
function pmir_db_var(string $query, array $values = []): mixed
{
    global $wpdb;
    if ($values === []) {
        $value = $wpdb->get_var($query); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- A fixed query with no values.
    } else {
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The query template is prepared here with every caller-supplied value.
        $value = $wpdb->get_var((string) $wpdb->prepare($query, ...$values));
    }
    pmir_db_check_read($wpdb);
    return $value;
}

/**
 * Read one deciding row; a database error is thrown, not returned as null.
 *
 * @param list<mixed> $values
 */
function pmir_db_row(string $query, array $values = []): ?stdClass
{
    global $wpdb;
    if ($values === []) {
        $row = $wpdb->get_row($query); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- A fixed query with no values.
    } else {
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The query template is prepared here with every caller-supplied value.
        $row = $wpdb->get_row((string) $wpdb->prepare($query, ...$values));
    }
    pmir_db_check_read($wpdb);
    return $row instanceof stdClass ? $row : null;
}

/**
 * @param list<mixed> $values
 * @return list<string>
 */
function pmir_db_col(string $query, array $values = []): array
{
    global $wpdb;
    if ($values === []) {
        $rows = $wpdb->get_col($query); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- A fixed query with no values.
    } else {
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The query template is prepared here with every caller-supplied value.
        $rows = $wpdb->get_col((string) $wpdb->prepare($query, ...$values));
    }
    pmir_db_check_read($wpdb);
    return is_array($rows) ? array_values(array_map(static fn(mixed $row): string => (string) $row, $rows)) : [];
}

/**
 * @param list<mixed> $values
 * @return list<stdClass>
 */
function pmir_db_results(string $query, array $values = []): array
{
    global $wpdb;
    if ($values === []) {
        $rows = $wpdb->get_results($query); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- A fixed query with no values.
    } else {
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The query template is prepared here with every caller-supplied value.
        $rows = $wpdb->get_results((string) $wpdb->prepare($query, ...$values));
    }
    pmir_db_check_read($wpdb);
    $objects = [];
    foreach (is_array($rows) ? $rows : [] as $row) {
        if ($row instanceof stdClass) {
            $objects[] = $row;
        }
    }
    return $objects;
}

function pmir_install_schema(): void
{
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $jobs = pmir_table('jobs');
    $images = pmir_table('images');
    $links = pmir_table('links');
    $seen = pmir_table('seen_posts');
    $requests = pmir_table('requests');
    // LinkedIn IDs are case-sensitive; WordPress's default collation is not.
    $urn = 'varchar(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL';
    $charset = $wpdb->get_charset_collate();
    // state is pending, imported, failed or blocked. attempts and retry_at count
    // failed tries and set the next one; last_progress is the health time;
    // links_spent_ms and links_started_ms carry the link lookup budget.
    // Integers have widths because dbDelta() before WordPress 7.2 otherwise
    // always finds a difference on MariaDB.
    $queries = [
        "CREATE TABLE $jobs (
        urn $urn,
        payload longtext,
        published_ms bigint(20) NOT NULL,
        state varchar(20) NOT NULL DEFAULT 'pending',
        wp_id bigint(20),
        error text,
        attempts int(11) NOT NULL DEFAULT 0,
        retry_at bigint(20) NOT NULL DEFAULT 0,
        last_progress bigint(20) NOT NULL DEFAULT 0,
        links_spent_ms bigint(20) NOT NULL DEFAULT 0,
        links_started_ms bigint(20) NOT NULL DEFAULT 0,
        PRIMARY KEY  (urn),
        KEY state (state, retry_at)
    ) $charset;",
        "CREATE TABLE $images (
        post_urn $urn,
        position int(11) NOT NULL,
        urn $urn,
        url text,
        expires bigint(20),
        alt text,
        attachment_id bigint(20),
        unavailable int(11) NOT NULL DEFAULT 0,
        PRIMARY KEY  (post_urn, position),
        KEY urn (urn)
    ) $charset;",
        "CREATE TABLE $links (
        post_urn $urn,
        position int(11) NOT NULL,
        url text NOT NULL,
        destination text,
        label text,
        resolved tinyint(4) NOT NULL DEFAULT 0,
        PRIMARY KEY  (post_urn, position),
        KEY pending (post_urn, resolved)
    ) $charset;",
        "CREATE TABLE $seen (
        urn $urn,
        outcome varchar(20) NOT NULL,
        reason text NOT NULL,
        first_seen bigint(20) NOT NULL,
        last_seen bigint(20) NOT NULL,
        seen int(11) NOT NULL DEFAULT 1,
        PRIMARY KEY  (urn),
        KEY outcome (outcome)
    ) $charset;",
        "CREATE TABLE $requests (
        urn $urn,
        requested_at bigint(20) NOT NULL,
        requested_by varchar(20) NOT NULL DEFAULT 'person',
        attempts int(11) NOT NULL DEFAULT 0,
        PRIMARY KEY  (urn),
        KEY waiting (requested_at, urn)
    ) $charset;",
    ];
    dbDelta($queries);
    if (dbDelta($queries, false) === []) {
        update_option('pmir_schema_version', PMIR_SCHEMA_VERSION);
    }
}

function pmir_maybe_upgrade_schema(): void
{
    if ((int) get_option('pmir_schema_version', 0) < PMIR_SCHEMA_VERSION) {
        pmir_install_schema();
    }
}
