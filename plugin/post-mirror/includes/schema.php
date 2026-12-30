<?php

/**
 * Database tables and their stored schema version.
 */

if (!defined('ABSPATH')) {
    exit;
}

const PMIR_SCHEMA_VERSION = 5;

function pmir_table(string $name): string
{
    global $wpdb;
    return $wpdb->prefix . 'pmir_' . $name;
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
    dbDelta("CREATE TABLE $jobs (
        urn $urn,
        payload longtext,
        published_ms bigint NOT NULL,
        state varchar(20) NOT NULL DEFAULT 'pending',
        wp_id bigint,
        error text,
        attempts int NOT NULL DEFAULT 0,
        retry_at bigint NOT NULL DEFAULT 0,
        links_ready tinyint NOT NULL DEFAULT 0,
        links_spent_ms bigint NOT NULL DEFAULT 0,
        links_started_ms bigint NOT NULL DEFAULT 0,
        ready_at bigint NOT NULL DEFAULT 0,
        PRIMARY KEY  (urn),
        KEY state (state, retry_at)
    ) $charset;");
    dbDelta("CREATE TABLE $images (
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
    ) $charset;");
    dbDelta("CREATE TABLE $links (
        post_urn $urn,
        position int NOT NULL,
        url text NOT NULL,
        destination text,
        label text,
        resolved tinyint NOT NULL DEFAULT 0,
        PRIMARY KEY  (post_urn, position),
        KEY pending (post_urn, resolved)
    ) $charset;");
    dbDelta("CREATE TABLE $seen (
        urn $urn,
        outcome varchar(20) NOT NULL,
        reason text NOT NULL,
        first_seen bigint NOT NULL,
        last_seen bigint NOT NULL,
        seen int NOT NULL DEFAULT 1,
        PRIMARY KEY  (urn),
        KEY outcome (outcome)
    ) $charset;");
    dbDelta("CREATE TABLE $requests (
        urn $urn,
        requested_at bigint NOT NULL,
        PRIMARY KEY  (urn),
        KEY waiting (requested_at, urn)
    ) $charset;");
    update_option('pmir_schema_version', PMIR_SCHEMA_VERSION);
}

function pmir_maybe_upgrade_schema(): void
{
    if ((int) get_option('pmir_schema_version', 0) < PMIR_SCHEMA_VERSION) {
        pmir_install_schema();
    }
}
