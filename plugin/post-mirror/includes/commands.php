<?php

/**
 * Operator commands: fetch a post again, reconcile with WordPress, and report.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin owns its queue tables and reads fresh state for each command.

/**
 * Record an open request for a post. A person's request replaces an automatic
 * one, never the reverse, and starts counting failures again. A repeated
 * automatic failure moves it to the end of the queue. Returns true when a row
 * was added or changed.
 */
function pmir_request_post(mixed $urn, string $requested_by = 'person'): bool
{
    global $wpdb;
    $requested_by = $requested_by === 'automatic' ? 'automatic' : 'person';
    $now = time();
    $changed = pmir_db_write($wpdb->prepare(
        "INSERT INTO {$wpdb->prefix}pmir_requests (urn, requested_at, requested_by, attempts) VALUES (%s, %d, %s, %d)
         ON DUPLICATE KEY UPDATE
            requested_at = IF(%s = 'person' AND requested_by = 'person', requested_at, %d),
            attempts = IF(%s = 'person', IF(requested_by = 'person', attempts, 0), attempts + 1),
            requested_by = IF(%s = 'person', 'person', requested_by)",
        (string) $urn,
        $now,
        $requested_by,
        $requested_by === 'automatic' ? 1 : 0,
        $requested_by,
        $now,
        $requested_by,
        $requested_by,
    ));
    return $changed > 0;
}

/** End requests that LinkedIn keeps failing; the posts stay in the rejected list. */
function pmir_end_failing_requests(): void
{
    global $wpdb;
    pmir_db_write($wpdb->prepare(
        "DELETE FROM {$wpdb->prefix}pmir_requests WHERE attempts >= %d",
        PMIR_REQUEST_ATTEMPTS,
    ));
}

/** Who asked for a post, or null when nobody did. */
function pmir_request_source(mixed $urn): ?string
{
    global $wpdb;
    $source = pmir_db_var($wpdb->prepare(
        "SELECT requested_by FROM {$wpdb->prefix}pmir_requests WHERE urn = %s",
        (string) $urn,
    ));
    return $source === null ? null : (string) $source;
}

function pmir_is_requested(mixed $urn): bool
{
    return pmir_request_source($urn) !== null;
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
    if (pmir_request_source($urn) === 'person') {
        return ['ok' => true, 'message' => sprintf(
            /* translators: %s: LinkedIn post URN. */
            __('%s is already requested; nothing changed.', 'post-mirror'),
            $urn,
        )];
    }
    $job = pmir_db_row($wpdb->prepare(
        "SELECT urn, state, wp_id FROM {$wpdb->prefix}pmir_jobs WHERE urn = %s",
        $urn,
    ));
    if ($job !== null) {
        return pmir_fetch_job_result($job, $urn);
    }
    pmir_request_post($urn);
    return ['ok' => true, 'message' => sprintf(
        /* translators: %s: LinkedIn post URN. */
        __('Requested %s; the next recovery run will collect it.', 'post-mirror'),
        $urn,
    )];
}

/**
 * @return array{ok: bool, message: string}
 */
function pmir_fetch_job_result(stdClass $job, string $urn): array
{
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
        return pmir_fetch_imported_result($urn, pmir_fetch_imported_post($urn, $job));
    }
    return ['ok' => false, 'message' => sprintf(
        /* translators: 1: queue state, 2: LinkedIn post URN. */
        __('Unknown queue state %1$s for %2$s.', 'post-mirror'),
        $state,
        $urn,
    )];
}

/**
 * @return array{id: int, status: string, source: string}|null
 */
function pmir_fetch_imported_post(string $urn, stdClass $job): ?array
{
    if ($job->wp_id !== null) {
        $found = get_post((int) $job->wp_id);
        if ($found === null) {
            return null;
        }
        return [
            'id' => (int) $found->ID,
            'status' => (string) $found->post_status,
            'source' => (string) get_post_meta($found->ID, '_linkedin_mirror_source', true),
        ];
    }
    global $wpdb;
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
            $matches[] = [
                'id' => (int) $found->ID,
                'status' => (string) $found->post_status,
                'source' => (string) get_post_meta($found->ID, '_linkedin_mirror_source', true),
            ];
        }
    }
    return pmir_first_non_trash_post($matches);
}

/**
 * @param list<array{id: int, status: string, source: string}> $matches
 * @return array{id: int, status: string, source: string}|null
 */
function pmir_first_non_trash_post(array $matches): ?array
{
    foreach ($matches as $match) {
        if ($match['status'] !== 'trash') {
            return $match;
        }
    }
    return $matches[0] ?? null;
}

/**
 * @param array{id: int, status: string, source: string}|null $post
 * @return array{ok: bool, message: string}
 */
function pmir_fetch_imported_result(string $urn, ?array $post): array
{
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
    $known = pmir_reconcile_known_urns();
    $known_ids = pmir_reconcile_known_ids($jobs);
    $posts_by_id = pmir_reconcile_posts_by_id($jobs);
    [$sources_by_urn, $source_ids] = pmir_reconcile_sources_by_urn($jobs);
    $known_ids += $source_ids;
    $classified = pmir_reconcile_jobs($jobs, $posts_by_id, $sources_by_urn);
    $unknown = pmir_reconcile_unknown_imports($known, $known_ids);
    return [
        'missing' => $classified['missing'],
        'in_trash' => $classified['in_trash'],
        'reassigned' => $classified['reassigned'],
        'unknown_imports' => $unknown,
        'counts' => [
            'missing' => count($classified['missing']),
            'in_trash' => count($classified['in_trash']),
            'reassigned' => count($classified['reassigned']),
            'unknown_imports' => count($unknown),
        ],
    ];
}

/** @return array<string, true> */
function pmir_reconcile_known_urns(): array
{
    global $wpdb;
    $known = [];
    foreach ($wpdb->get_col("SELECT urn FROM {$wpdb->prefix}pmir_jobs") as $urn) {
        $known[(string) $urn] = true;
    }
    return $known;
}

/**
 * @param array<int, array<string, mixed>> $jobs
 * @return array<int, true>
 */
function pmir_reconcile_known_ids(array $jobs): array
{
    $known_ids = [];
    foreach ($jobs as $job) {
        if ($job['wp_id'] !== null) {
            $known_ids[(int) $job['wp_id']] = true;
        }
    }
    return $known_ids;
}

/**
 * @param array<int, array<string, mixed>> $jobs
 * @return array<int, array{id: int, status: string, source: string}>
 */
function pmir_reconcile_posts_by_id(array $jobs): array
{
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
    return $posts_by_id;
}

/**
 * @param array<int, array<string, mixed>> $jobs
 * @return array{0: array<string, list<array{urn: string, id: int, status: string, source: string}>>, 1: array<int, true>}
 */
function pmir_reconcile_sources_by_urn(array $jobs): array
{
    global $wpdb;
    $sources_by_urn = [];
    $known_ids = [];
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
    return [$sources_by_urn, $known_ids];
}

/**
 * @param array<int, array<string, mixed>> $jobs
 * @param array<int, array{id: int, status: string, source: string}> $posts_by_id
 * @param array<string, list<array{urn: string, id: int, status: string, source: string}>> $sources_by_urn
 * @return array{missing: list<array{urn: string, wp_id: int|null}>, in_trash: list<array{urn: string, wp_id: int}>, reassigned: list<array{urn: string, wp_id: int, wordpress_source: string}>}
 */
function pmir_reconcile_jobs(array $jobs, array $posts_by_id, array $sources_by_urn): array
{
    $missing = [];
    $in_trash = [];
    $reassigned = [];
    foreach ($jobs as $job) {
        $urn = (string) $job['urn'];
        $wp_id = $job['wp_id'] === null ? null : (int) $job['wp_id'];
        $post = pmir_reconcile_find_post($wp_id, $urn, $posts_by_id, $sources_by_urn);
        if ($post === null) {
            $missing[] = ['urn' => $urn, 'wp_id' => $wp_id];
        } elseif ($post['status'] === 'trash') {
            $in_trash[] = ['urn' => $urn, 'wp_id' => (int) $post['id']];
        } elseif ($post['source'] !== '' && $post['source'] !== $urn) {
            $reassigned[] = ['urn' => $urn, 'wp_id' => (int) $post['id'], 'wordpress_source' => $post['source']];
        }
    }
    return ['missing' => $missing, 'in_trash' => $in_trash, 'reassigned' => $reassigned];
}

/**
 * @param array<int, array{id: int, status: string, source: string}> $posts_by_id
 * @param array<string, list<array{urn: string, id: int, status: string, source: string}>> $sources_by_urn
 * @return array{id: int, status: string, source: string}|null
 */
function pmir_reconcile_find_post(?int $wp_id, string $urn, array $posts_by_id, array $sources_by_urn): ?array
{
    if ($wp_id !== null) {
        return $posts_by_id[$wp_id] ?? null;
    }
    return pmir_first_non_trash_post($sources_by_urn[$urn] ?? []);
}

/**
 * @param array<string, true> $known
 * @param array<int, true> $known_ids
 * @return list<array{urn: string, wp_id: int}>
 */
function pmir_reconcile_unknown_imports(array $known, array $known_ids): array
{
    global $wpdb;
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
    return $unknown;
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
