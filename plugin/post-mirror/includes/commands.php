<?php

/**
 * Operator commands: fetch a post again, reconcile with WordPress, and report.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin owns its queue tables and reads fresh state for each command.

/** Record an open fetch request; return false when one is already open. */
function pmir_request_post(mixed $urn): bool
{
    global $wpdb;
    $added = $wpdb->query($wpdb->prepare(
        "INSERT IGNORE INTO {$wpdb->prefix}pmir_requests (urn, requested_at) VALUES (%s, %d)",
        (string) $urn,
        time(),
    ));
    return $added !== false && (int) $added > 0;
}

function pmir_is_requested(mixed $urn): bool
{
    global $wpdb;
    return (bool) $wpdb->get_var($wpdb->prepare(
        "SELECT 1 FROM {$wpdb->prefix}pmir_requests WHERE urn = %s",
        (string) $urn,
    ));
}

/**
 * Turn what a person typed into a post URN, or explain why it can't be used.
 * Returns ['urn' => string|null, 'error' => string].
 *
 * @return array{urn: string|null, error: string}
 */
function pmir_parse_fetch_input(mixed $value): array
{
    $value = trim((string) $value);
    if ($value === '') {
        return ['urn' => null, 'error' => __('Enter a LinkedIn post URN or address.', 'post-mirror')];
    }
    $activity_error = __('A LinkedIn activity number cannot be used to fetch a post. Use the post\'s URN (urn:li:share:... or urn:li:ugcPost:...). You can find it in the post\'s address on LinkedIn, or in the Watch organization posts output in Make.', 'post-mirror');
    if (preg_match(PMIR_POST_URN, $value) === 1) {
        return ['urn' => $value, 'error' => ''];
    }
    if (preg_match('/^urn:li:activity:[0-9]+$/iD', $value) === 1) {
        return ['urn' => null, 'error' => $activity_error];
    }
    $decoded = rawurldecode($value);
    if (preg_match('~/feed/update/(urn:li:(?:share|ugcPost):[0-9]+)(?:[/?#]|$)~', $decoded, $match) === 1) {
        return ['urn' => $match[1], 'error' => ''];
    }
    if (preg_match('~linkedin\.com/posts/[^/?#]+-(share|ugcPost)-([0-9]+)(?:[-/?#]|$)~i', $decoded, $match) === 1) {
        $type = strtolower($match[1]) === 'share' ? 'share' : 'ugcPost';
        return ['urn' => 'urn:li:' . $type . ':' . $match[2], 'error' => ''];
    }
    if (stripos($decoded, 'urn:li:activity:') !== false
        || preg_match('~activity-[0-9]+~i', $decoded) === 1) {
        return ['urn' => null, 'error' => $activity_error];
    }
    return ['urn' => null, 'error' => __('Not a LinkedIn post URN (expected urn:li:share or urn:li:ugcPost)', 'post-mirror')];
}

/**
 * Apply the fetch rules, changing only the requests table.
 * Returns ['ok' => bool, 'message' => string].
 *
 * @return array{ok: bool, message: string}
 */
function pmir_fetch_post(mixed $urn): array
{
    global $wpdb;
    $urn = (string) $urn;
    if (preg_match(PMIR_POST_URN, $urn) !== 1) {
        return ['ok' => false, 'message' => __('Not a LinkedIn post URN (expected urn:li:share or urn:li:ugcPost)', 'post-mirror')];
    }
    if (pmir_is_requested($urn)) {
        return ['ok' => true, 'message' => sprintf(
            /* translators: %s: LinkedIn post URN. */
            __('%s is already requested; nothing changed.', 'post-mirror'),
            $urn,
        )];
    }
    $job = $wpdb->get_row($wpdb->prepare(
        "SELECT urn, state, wp_id FROM {$wpdb->prefix}pmir_jobs WHERE urn = %s",
        $urn,
    ));
    if ($job) {
        $state = (string) $job->state;
        if (in_array($state, ['pending', 'ready', 'processing'], true)) {
            return ['ok' => false, 'message' => sprintf(
                /* translators: 1: LinkedIn post URN, 2: queue state. */
                __('Cannot fetch %1$s: it is already queued (%2$s).', 'post-mirror'),
                $urn,
                $state,
            )];
        }
        if (in_array($state, ['failed', 'blocked'], true)) {
            return [
                'ok' => false,
                'message' => sprintf(
                    /* translators: 1: LinkedIn post URN, 2: queue state. */
                    __('Cannot fetch %1$s: its job is %2$s; retry it first from Settings > Post Mirror.', 'post-mirror'),
                    $urn,
                    $state,
                ),
            ];
        }
        if ($state === 'imported') {
            $post = null;
            if ($job->wp_id !== null) {
                $found = get_post((int) $job->wp_id);
                if ($found !== null) {
                    $post = ['id' => (int) $found->ID, 'status' => (string) $found->post_status,
                        'source' => (string) get_post_meta($found->ID, '_linkedin_mirror_source', true)];
                }
            } else {
                $ids = $wpdb->get_col($wpdb->prepare(
                    "SELECT p.ID FROM {$wpdb->posts} p
                     JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
                       AND m.meta_key = '_linkedin_mirror_source' AND m.meta_value = %s
                     WHERE p.post_type = 'post' AND p.post_status <> 'auto-draft'
                     ORDER BY p.ID",
                    $urn,
                ));
                $matches = [];
                foreach ($ids as $id) {
                    $found = get_post((int) $id);
                    if ($found !== null) {
                        $matches[] = ['id' => (int) $found->ID, 'status' => (string) $found->post_status,
                            'source' => (string) get_post_meta($found->ID, '_linkedin_mirror_source', true)];
                    }
                }
                foreach ($matches as $match) {
                    if ($match['status'] !== 'trash') {
                        $post = $match;
                        break;
                    }
                }
                if ($post === null && $matches !== []) {
                    $post = $matches[0];
                }
            }
            if ($post === null) {
                pmir_request_post($urn);
                return ['ok' => true, 'message' => sprintf(
                    /* translators: %s: LinkedIn post URN. */
                    __('Requested %s; its WordPress post is gone.', 'post-mirror'),
                    $urn,
                )];
            }
            if ($post['source'] !== '' && $post['source'] !== $urn) {
                pmir_request_post($urn);
                return [
                    'ok' => true,
                    'message' => sprintf(
                        /* translators: %s: LinkedIn post URN. */
                        __('Requested %s; its WordPress ID now belongs to another LinkedIn post.', 'post-mirror'),
                        $urn,
                    ),
                ];
            }
            if ($post['status'] === 'trash') {
                pmir_request_post($urn);
                return ['ok' => true, 'message' => sprintf(
                    /* translators: %s: LinkedIn post URN. */
                    __('Requested %s; its WordPress post is in the trash.', 'post-mirror'),
                    $urn,
                )];
            }
            return [
                'ok' => false,
                'message' => sprintf(
                    /* translators: 1: LinkedIn post URN, 2: WordPress post ID, 3: WordPress post status. */
                    __('Cannot fetch %1$s: it is already imported as WordPress post %2$d (%3$s).', 'post-mirror'),
                    $urn,
                    (int) $post['id'],
                    (string) $post['status'],
                ),
            ];
        }
        return ['ok' => false, 'message' => sprintf(
            /* translators: 1: queue state, 2: LinkedIn post URN. */
            __('Unknown queue state %1$s for %2$s.', 'post-mirror'),
            $state,
            $urn,
        )];
    }
    pmir_request_post($urn);
    return ['ok' => true, 'message' => sprintf(
        /* translators: %s: LinkedIn post URN. */
        __('Requested %s; the next fetch scenario run will collect it.', 'post-mirror'),
        $urn,
    )];
}

/**
 * Compare the import queue with WordPress without changing either side.
 *
 * @return array{missing: list<array{urn: string, wp_id: int|null}>, in_trash: list<array{urn: string, wp_id: int}>, reassigned: list<array{urn: string, wp_id: int, wordpress_source: mixed}>, unknown_imports: list<array{urn: string, wp_id: int}>, counts: array{missing: int, in_trash: int, reassigned: int, unknown_imports: int}}
 */
function pmir_reconcile(): array
{
    global $wpdb;
    $jobs = $wpdb->get_results(
        "SELECT urn, wp_id FROM {$wpdb->prefix}pmir_jobs WHERE state = 'imported' ORDER BY urn",
        ARRAY_A,
    );
    $known = [];
    foreach ($wpdb->get_col("SELECT urn FROM {$wpdb->prefix}pmir_jobs") as $urn) {
        $known[(string) $urn] = true;
    }
    $known_ids = [];
    foreach ($jobs as $job) {
        if ($job['wp_id'] !== null) {
            $known_ids[(int) $job['wp_id']] = true;
        }
    }
    $posts_by_id = [];
    $with_ids = [];
    foreach ($jobs as $job) {
        if ($job['wp_id'] !== null) {
            $with_ids[] = $job;
        }
    }
    foreach (array_chunk($with_ids, 100) as $batch) {
        foreach ($batch as $job) {
            $post = get_post((int) $job['wp_id']);
            if ($post !== null) {
                $posts_by_id[(int) $post->ID] = [
                    'id' => (int) $post->ID,
                    'status' => (string) $post->post_status,
                    'source' => (string) get_post_meta($post->ID, '_linkedin_mirror_source', true),
                ];
            }
        }
    }
    $sources_by_urn = [];
    $without_ids = [];
    foreach ($jobs as $job) {
        if ($job['wp_id'] === null) {
            $without_ids[] = $job;
        }
    }
    foreach (array_chunk($without_ids, 100) as $batch) {
        foreach ($batch as $job) {
            $urn = (string) $job['urn'];
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT p.ID, p.post_status FROM {$wpdb->posts} p
                 JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
                   AND m.meta_key = '_linkedin_mirror_source' AND m.meta_value = %s
                 WHERE p.post_type = 'post' AND p.post_status <> 'auto-draft'
                 ORDER BY p.ID",
                $urn,
            ));
            foreach ($rows as $row) {
                $found = [
                    'urn' => $urn,
                    'id' => (int) $row->ID,
                    'status' => (string) $row->post_status,
                    'source' => $urn,
                ];
                $sources_by_urn[$urn][] = $found;
                $known_ids[(int) $row->ID] = true;
            }
        }
    }
    $missing = [];
    $in_trash = [];
    $reassigned = [];
    foreach ($jobs as $job) {
        $urn = (string) $job['urn'];
        $wp_id = $job['wp_id'] === null ? null : (int) $job['wp_id'];
        $post = null;
        if ($wp_id !== null) {
            $post = $posts_by_id[$wp_id] ?? null;
        } else {
            $matches = $sources_by_urn[$urn] ?? [];
            foreach ($matches as $match) {
                if ($match['status'] !== 'trash') {
                    $post = $match;
                    break;
                }
            }
            if ($post === null && $matches !== []) {
                $post = $matches[0];
            }
        }
        if ($post === null) {
            $missing[] = ['urn' => $urn, 'wp_id' => $wp_id];
        } elseif ($post['status'] === 'trash') {
            $in_trash[] = ['urn' => $urn, 'wp_id' => (int) $post['id']];
        } elseif ($post['source'] !== '' && $post['source'] !== $urn) {
            $reassigned[] = ['urn' => $urn, 'wp_id' => (int) $post['id'], 'wordpress_source' => $post['source']];
        }
    }
    $unknown = [];
    $after_id = 0;
    while (true) {
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID, m.meta_value AS urn
             FROM {$wpdb->posts} p
             JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
               AND m.meta_key = '_linkedin_mirror_source'
             JOIN {$wpdb->postmeta} c ON c.post_id = p.ID
               AND c.meta_key = '_linkedin_mirror_complete' AND c.meta_value = '1'
             WHERE p.post_type = 'post' AND p.post_status NOT IN ('trash', 'auto-draft')
               AND p.ID > %d
             ORDER BY p.ID
             LIMIT %d",
            $after_id,
            100,
        ));
        foreach ($rows as $row) {
            $urn = (string) $row->urn;
            if (!isset($known[$urn]) && !isset($known_ids[(int) $row->ID])) {
                $unknown[] = ['urn' => $urn, 'wp_id' => (int) $row->ID];
            }
        }
        if (count($rows) < 100) {
            break;
        }
        $after_id = (int) $rows[count($rows) - 1]->ID;
    }
    return [
        'missing' => $missing,
        'in_trash' => $in_trash,
        'reassigned' => $reassigned,
        'unknown_imports' => $unknown,
        'counts' => [
            'missing' => count($missing),
            'in_trash' => count($in_trash),
            'reassigned' => count($reassigned),
            'unknown_imports' => count($unknown),
        ],
    ];
}

/**
 * Count every post seen and group the reasons for skipped and rejected ones.
 *
 * @return array{total: int, imported: int, failed: int, blocked: int, pending: int, processing: int, rejected: int, skipped: int, reasons: list<array{outcome: string, reason: string, count: int}>, skipped_reshares: list<array{urn: string, reason: string, first_seen: string, last_seen: string}>}
 */
function pmir_report(): array
{
    global $wpdb;
    $total = (int) $wpdb->get_var(
        "SELECT COUNT(*) FROM (SELECT urn FROM {$wpdb->prefix}pmir_jobs UNION SELECT urn FROM {$wpdb->prefix}pmir_seen_posts) AS seen_posts",
    );
    $jobs = [];
    foreach ($wpdb->get_results("SELECT state, COUNT(*) AS n FROM {$wpdb->prefix}pmir_jobs GROUP BY state") as $row) {
        $jobs[(string) $row->state] = (int) $row->n;
    }
    $outcomes = [];
    foreach ($wpdb->get_results(
        "SELECT outcome, COUNT(*) AS n FROM {$wpdb->prefix}pmir_seen_posts
         WHERE urn NOT IN (SELECT urn FROM {$wpdb->prefix}pmir_jobs) GROUP BY outcome",
    ) as $row) {
        $outcomes[(string) $row->outcome] = (int) $row->n;
    }
    $reasons = [];
    foreach ($wpdb->get_results(
        "SELECT outcome, reason, COUNT(*) AS count FROM {$wpdb->prefix}pmir_seen_posts
         WHERE urn NOT IN (SELECT urn FROM {$wpdb->prefix}pmir_jobs)
         GROUP BY outcome, reason ORDER BY outcome, count DESC, reason",
    ) as $row) {
        $reasons[] = [
            'outcome' => (string) $row->outcome,
            'reason' => (string) $row->reason,
            'count' => (int) $row->count,
        ];
    }
    $skipped_reshares = [];
    foreach ($wpdb->get_results($wpdb->prepare(
        "SELECT urn, reason, first_seen, last_seen FROM {$wpdb->prefix}pmir_seen_posts
         WHERE outcome = 'skipped' AND reason IN (%s, %s)
           AND urn NOT IN (SELECT urn FROM {$wpdb->prefix}pmir_jobs)
         ORDER BY last_seen DESC, urn",
        PMIR_SHORT_RESHARE_REASON,
        PMIR_LEGACY_RESHARE_REASON,
    )) as $row) {
        $skipped_reshares[] = [
            'urn' => (string) $row->urn,
            'reason' => (string) $row->reason,
            'first_seen' => pmir_iso_time($row->first_seen),
            'last_seen' => pmir_iso_time($row->last_seen),
        ];
    }
    return [
        'total' => $total,
        'imported' => $jobs['imported'] ?? 0,
        'failed' => $jobs['failed'] ?? 0,
        'blocked' => $jobs['blocked'] ?? 0,
        'pending' => ($jobs['pending'] ?? 0) + ($jobs['ready'] ?? 0),
        'processing' => $jobs['processing'] ?? 0,
        'rejected' => $outcomes['rejected'] ?? 0,
        'skipped' => $outcomes['skipped'] ?? 0,
        'reasons' => $reasons,
        'skipped_reshares' => $skipped_reshares,
    ];
}
