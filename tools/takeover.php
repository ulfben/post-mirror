<?php

/**
 * Take over a queue database from the terminal importer, once.
 *
 * Run from the WordPress root with WP-CLI:
 *
 *   wp eval-file tools/takeover.php <path-to-queue.sqlite3> [apply]
 *
 * Without "apply" it opens the file read-only, changes nothing and prints what
 * it would do. With "apply" it copies every job, image, seen post and open
 * request into the plugin's queue tables. A record the plugin already has is
 * kept and listed. The script refuses a file that is not schema version 5,
 * belongs to another organisation, or has jobs in "processing".
 */

if (!defined('ABSPATH')) {
    exit;
}

if (!defined('WP_CLI') || !WP_CLI) {
    fwrite(STDERR, "Run this with WP-CLI: wp eval-file tools/takeover.php <queue.sqlite3> [apply]\n");
    exit(1);
}

if (!function_exists('pmir_table')) {
    WP_CLI::error('Post Mirror is not active.');
}

$pmir_args = isset($args) && is_array($args) ? $args : [];
if (count($pmir_args) < 1 || count($pmir_args) > 2) {
    WP_CLI::error('Usage: wp eval-file tools/takeover.php <path-to-queue.sqlite3> [apply]');
}
$pmir_path = (string) $pmir_args[0];
$pmir_apply = isset($pmir_args[1]) && $pmir_args[1] === 'apply';
if (isset($pmir_args[1]) && $pmir_args[1] !== 'apply') {
    WP_CLI::error('The second argument must be apply.');
}
if (!is_file($pmir_path) || !is_readable($pmir_path)) {
    WP_CLI::error("Cannot read queue database: $pmir_path");
}

$pmir_organization = pmir_normalize_organization(get_option('pmir_organization'));
if ($pmir_organization === null) {
    WP_CLI::error('Set the LinkedIn organisation in Settings > Post Mirror before taking over a queue.');
}

try {
    $pmir_options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
    if (defined('PDO::SQLITE_ATTR_OPEN_FLAGS') && defined('PDO::SQLITE_OPEN_READONLY')) {
        $pmir_options[PDO::SQLITE_ATTR_OPEN_FLAGS] = PDO::SQLITE_OPEN_READONLY;
    }
    $pmir_db = new PDO('sqlite:' . $pmir_path, null, null, $pmir_options);
    $pmir_db->query('SELECT 1 FROM sqlite_master LIMIT 1');
} catch (Throwable $e) {
    WP_CLI::error('Cannot open queue database: ' . $e->getMessage());
}

try {
    $pmir_version = (int) $pmir_db->query('PRAGMA user_version')->fetchColumn();
    if ($pmir_version !== 5) {
        WP_CLI::error("Refusing queue schema version $pmir_version; this takeover reads only schema version 5.");
    }
    $pmir_tables = $pmir_db->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['jobs', 'images', 'seen_posts', 'requests'] as $pmir_required) {
        if (!in_array($pmir_required, $pmir_tables, true)) {
            WP_CLI::error("Refusing queue database: the $pmir_required table is missing.");
        }
    }

    $pmir_processing = (int) $pmir_db->query(
        "SELECT COUNT(*) FROM jobs WHERE state = 'processing'",
    )->fetchColumn();
    if ($pmir_processing > 0) {
        WP_CLI::error("Refusing queue database: $pmir_processing job(s) are in processing. Stop the worker and let it finish first.");
    }

    $pmir_jobs = $pmir_db->query(
        'SELECT urn, payload, published_ms, state, wp_id, error, retry_at, attempts FROM jobs ORDER BY urn',
    )->fetchAll(PDO::FETCH_ASSOC);
    $pmir_images = $pmir_db->query(
        'SELECT post_urn, position, urn, url, expires, attachment_id, alt_text, unavailable_attempts '
        . 'FROM images ORDER BY post_urn, position',
    )->fetchAll(PDO::FETCH_ASSOC);
    $pmir_seen = $pmir_db->query(
        'SELECT urn, outcome, reason, first_seen, last_seen, seen FROM seen_posts ORDER BY urn',
    )->fetchAll(PDO::FETCH_ASSOC);
    $pmir_requests = $pmir_db->query(
        'SELECT urn, requested_at FROM requests ORDER BY urn',
    )->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    WP_CLI::error('Cannot read queue database: ' . $e->getMessage());
}

// The v1.0.0 queue stores no organisation of its own. The post payloads carry
// the author, so every stored author must be the configured organisation.
$pmir_foreign = null;
foreach ($pmir_jobs as $pmir_job) {
    if (!is_string($pmir_job['payload']) || $pmir_job['payload'] === '') {
        continue;
    }
    $pmir_raw = json_decode($pmir_job['payload'], true);
    if (!is_array($pmir_raw)) {
        continue;
    }
    $pmir_author = $pmir_raw['author'] ?? null;
    if (is_string($pmir_author) && $pmir_author !== '' && $pmir_author !== $pmir_organization) {
        $pmir_foreign = $pmir_author;
        break;
    }
}
if ($pmir_foreign !== null) {
    WP_CLI::error(
        "Refusing queue database: it contains posts from another organisation ($pmir_foreign), "
        . "not the configured $pmir_organization.",
    );
}

$pmir_states = ['pending', 'ready', 'processing', 'imported', 'failed', 'blocked'];
foreach ($pmir_jobs as $pmir_job) {
    if (!in_array($pmir_job['state'], $pmir_states, true)) {
        WP_CLI::error('Refusing queue database: unknown job state ' . $pmir_job['state']);
    }
}

global $wpdb;
$pmir_jobs_table = pmir_table('jobs');
$pmir_images_table = pmir_table('images');
$pmir_links_table = pmir_table('links');
$pmir_seen_table = pmir_table('seen_posts');
$pmir_requests_table = pmir_table('requests');

$pmir_have_jobs = array_fill_keys(
    array_map('strval', $wpdb->get_col("SELECT urn FROM {$wpdb->prefix}pmir_jobs")),
    true,
);
$pmir_have_images = [];
foreach ($wpdb->get_results("SELECT post_urn, position FROM {$wpdb->prefix}pmir_images") as $pmir_row) {
    $pmir_have_images[$pmir_row->post_urn . '#' . (int) $pmir_row->position] = true;
}
$pmir_have_seen = array_fill_keys(
    array_map('strval', $wpdb->get_col("SELECT urn FROM {$wpdb->prefix}pmir_seen_posts")),
    true,
);
$pmir_have_requests = array_fill_keys(
    array_map('strval', $wpdb->get_col("SELECT urn FROM {$wpdb->prefix}pmir_requests")),
    true,
);

$pmir_omit_people = (bool) get_option('pmir_omit_trailing_people', '1');
$pmir_now = time();
$pmir_counts = [
    'jobs_new' => 0, 'jobs_existing' => 0,
    'images_new' => 0, 'images_existing' => 0,
    'links_new' => 0,
    'seen_new' => 0, 'seen_existing' => 0,
    'requests_new' => 0, 'requests_existing' => 0,
];
$pmir_images_by_post = [];
foreach ($pmir_images as $pmir_image) {
    $pmir_images_by_post[(string) $pmir_image['post_urn']][] = $pmir_image;
}
$pmir_new_jobs = [];

$pmir_verb = static function ($new, $existing) use ($pmir_apply) {
    if ($pmir_apply) {
        return [$new, $existing];
    }
    return ['would ' . $new, 'would keep ' . $existing];
};

WP_CLI::line("Queue: $pmir_path (schema version $pmir_version)");
WP_CLI::line($pmir_apply ? 'Mode: apply' : 'Mode: dry run (nothing will be changed; add apply to write)');

if ($pmir_apply) {
    $wpdb->query('START TRANSACTION');
}

try {
    foreach ($pmir_jobs as $pmir_job) {
        $pmir_urn = (string) $pmir_job['urn'];
        [$pmir_new, $pmir_existing] = $pmir_verb('import', 'existing plugin record');
        if (isset($pmir_have_jobs[$pmir_urn])) {
            $pmir_counts['jobs_existing']++;
            WP_CLI::line("- job $pmir_urn ({$pmir_job['state']}): $pmir_existing kept");
            continue;
        }
        $pmir_state = (string) $pmir_job['state'];
        $pmir_wp_id = $pmir_job['wp_id'] === null ? null : (int) $pmir_job['wp_id'];
        $pmir_payload = $pmir_job['payload'];
        $pmir_links = [];
        $pmir_links_ready = 1;
        if (in_array($pmir_state, ['pending', 'ready', 'failed', 'blocked'], true)
            && is_string($pmir_payload) && $pmir_payload !== '') {
            $pmir_raw = json_decode($pmir_payload, true);
            if (is_array($pmir_raw) && isset($pmir_raw['commentary']) && is_string($pmir_raw['commentary'])) {
                $pmir_pending_short = 0;
                foreach (pmir_extract_links($pmir_raw['commentary'], $pmir_omit_people) as $pmir_i => $pmir_url) {
                    $pmir_short = pmir_is_shortened_link($pmir_url);
                    if ($pmir_short) {
                        $pmir_pending_short++;
                    }
                    $pmir_links[] = [
                        'post_urn' => $pmir_urn,
                        'position' => $pmir_i + 1,
                        'url' => $pmir_url,
                        'destination' => $pmir_short ? null : pmir_clean_url($pmir_url),
                        'label' => $pmir_short ? null : $pmir_url,
                        'resolved' => $pmir_short ? 0 : 1,
                    ];
                }
                if ($pmir_pending_short > 0) {
                    $pmir_links_ready = 0;
                }
            }
        }
        if ($pmir_state === 'pending' || $pmir_state === 'ready') {
            $pmir_plugin_state = 'pending';
            $pmir_ready_at = ($pmir_state === 'ready' && $pmir_links_ready === 1) ? $pmir_now : 0;
        } else {
            $pmir_plugin_state = $pmir_state;
            $pmir_ready_at = 0;
        }
        $pmir_row = [
            'urn' => $pmir_urn,
            'payload' => $pmir_payload,
            'published_ms' => (int) $pmir_job['published_ms'],
            'state' => $pmir_plugin_state,
            'wp_id' => $pmir_wp_id,
            'error' => $pmir_job['error'],
            'attempts' => (int) $pmir_job['attempts'],
            'retry_at' => (int) $pmir_job['retry_at'],
            'links_ready' => $pmir_links_ready,
            'links_spent_ms' => 0,
            'links_started_ms' => 0,
            'ready_at' => $pmir_ready_at,
        ];
        if ($pmir_apply) {
            $pmir_ok = $wpdb->insert($pmir_jobs_table, $pmir_row);
            if ($pmir_ok === false) {
                throw new RuntimeException("Could not insert job $pmir_urn: " . $wpdb->last_error);
            }
            foreach ($pmir_links as $pmir_link) {
                $pmir_ok = $wpdb->insert($pmir_links_table, $pmir_link);
                if ($pmir_ok === false) {
                    throw new RuntimeException("Could not insert links for $pmir_urn: " . $wpdb->last_error);
                }
            }
        }
        $pmir_new_jobs[$pmir_urn] = true;
        $pmir_have_jobs[$pmir_urn] = true;
        $pmir_counts['jobs_new']++;
        $pmir_counts['links_new'] += count($pmir_links);
        $pmir_suffix = $pmir_wp_id !== null ? " wp_id $pmir_wp_id" : '';
        $pmir_extra = $pmir_links ? ', ' . count($pmir_links) . ' link(s)' : '';
        WP_CLI::line("- job $pmir_urn ($pmir_state$pmir_suffix): $pmir_new$pmir_extra");
    }

    foreach ($pmir_images as $pmir_image) {
        $pmir_post = (string) $pmir_image['post_urn'];
        $pmir_key = $pmir_post . '#' . (int) $pmir_image['position'];
        if (isset($pmir_have_jobs[$pmir_post]) && !isset($pmir_new_jobs[$pmir_post])) {
            $pmir_counts['images_existing']++;
            continue;
        }
        if (isset($pmir_images_by_post[$pmir_post]) && isset($pmir_have_images[$pmir_key])) {
            $pmir_counts['images_existing']++;
            WP_CLI::line("- image $pmir_post #{$pmir_image['position']}: existing plugin record kept");
            continue;
        }
        $pmir_attachment = $pmir_image['attachment_id'] === null ? null : (int) $pmir_image['attachment_id'];
        $pmir_row = [
            'post_urn' => $pmir_post,
            'position' => (int) $pmir_image['position'],
            'urn' => (string) $pmir_image['urn'],
            'url' => $pmir_attachment === null ? $pmir_image['url'] : null,
            'expires' => $pmir_attachment === null ? ($pmir_image['expires'] === null ? null : (int) $pmir_image['expires']) : null,
            'alt' => $pmir_image['alt_text'],
            'attachment_id' => $pmir_attachment,
            'unavailable' => (int) $pmir_image['unavailable_attempts'],
        ];
        if ($pmir_apply) {
            $pmir_ok = $wpdb->insert($pmir_images_table, $pmir_row);
            if ($pmir_ok === false) {
                throw new RuntimeException("Could not insert image $pmir_key: " . $wpdb->last_error);
            }
        }
        $pmir_have_images[$pmir_key] = true;
        $pmir_counts['images_new']++;
        [$pmir_new] = $pmir_verb('import', 'existing plugin record');
        $pmir_status = $pmir_attachment !== null ? "attachment $pmir_attachment" : 'waiting';
        WP_CLI::line("- image $pmir_post #{$pmir_image['position']} ({$pmir_image['urn']}, $pmir_status): $pmir_new");
    }

    foreach ($pmir_seen as $pmir_row) {
        $pmir_urn = (string) $pmir_row['urn'];
        [$pmir_new, $pmir_existing] = $pmir_verb('import', 'existing plugin record');
        if (isset($pmir_have_seen[$pmir_urn])) {
            $pmir_counts['seen_existing']++;
            WP_CLI::line("- seen $pmir_urn ({$pmir_row['outcome']}): $pmir_existing kept");
            continue;
        }
        $pmir_insert = [
            'urn' => $pmir_urn,
            'outcome' => (string) $pmir_row['outcome'],
            'reason' => (string) $pmir_row['reason'],
            'first_seen' => (int) $pmir_row['first_seen'],
            'last_seen' => (int) $pmir_row['last_seen'],
            'seen' => (int) $pmir_row['seen'],
        ];
        if ($pmir_apply) {
            $pmir_ok = $wpdb->insert($pmir_seen_table, $pmir_insert);
            if ($pmir_ok === false) {
                throw new RuntimeException("Could not insert seen post $pmir_urn: " . $wpdb->last_error);
            }
        }
        $pmir_have_seen[$pmir_urn] = true;
        $pmir_counts['seen_new']++;
        WP_CLI::line("- seen $pmir_urn ({$pmir_insert['outcome']}): $pmir_new");
    }

    foreach ($pmir_requests as $pmir_row) {
        $pmir_urn = (string) $pmir_row['urn'];
        [$pmir_new, $pmir_existing] = $pmir_verb('import', 'existing plugin record');
        if (isset($pmir_have_requests[$pmir_urn])) {
            $pmir_counts['requests_existing']++;
            WP_CLI::line("- request $pmir_urn: $pmir_existing kept");
            continue;
        }
        if ($pmir_apply) {
            $pmir_ok = $wpdb->insert($pmir_requests_table, [
                'urn' => $pmir_urn,
                'requested_at' => (int) $pmir_row['requested_at'],
            ]);
            if ($pmir_ok === false) {
                throw new RuntimeException("Could not insert request $pmir_urn: " . $wpdb->last_error);
            }
        }
        $pmir_have_requests[$pmir_urn] = true;
        $pmir_counts['requests_new']++;
        WP_CLI::line("- request $pmir_urn: $pmir_new");
    }
} catch (Throwable $e) {
    if ($pmir_apply) {
        $wpdb->query('ROLLBACK');
    }
    WP_CLI::error($e->getMessage());
}

if ($pmir_apply) {
    $wpdb->query('COMMIT');
}

$pmir_mode = $pmir_apply ? 'Imported' : 'Would import';
WP_CLI::line(
    "$pmir_mode {$pmir_counts['jobs_new']} job(s), {$pmir_counts['images_new']} image(s), "
    . "{$pmir_counts['links_new']} link(s), {$pmir_counts['seen_new']} seen post(s), "
    . "{$pmir_counts['requests_new']} request(s).",
);
WP_CLI::line(
    "Kept existing plugin records: {$pmir_counts['jobs_existing']} job(s), "
    . "{$pmir_counts['images_existing']} image(s), {$pmir_counts['seen_existing']} seen post(s), "
    . "{$pmir_counts['requests_existing']} request(s).",
);
if (!$pmir_apply) {
    WP_CLI::line('Nothing was changed. Run again with apply to import.');
}
