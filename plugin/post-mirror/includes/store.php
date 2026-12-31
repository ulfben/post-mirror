<?php

/**
 * Changes to the queue tables, named after what happens to the post.
 */

if (!defined('ABSPATH')) {
    exit;
}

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
    $changed = pmir_db_write(
        "INSERT INTO {$wpdb->prefix}pmir_requests (urn, requested_at, requested_by, attempts) VALUES (%s, %d, %s, %d)
         ON DUPLICATE KEY UPDATE
            requested_at = IF(%s = 'person' AND requested_by = 'person', requested_at, %d),
            attempts = IF(%s = 'person', IF(requested_by = 'person', attempts, 0), attempts + 1),
            requested_by = IF(%s = 'person', 'person', requested_by)",
        [(string) $urn, $now, $requested_by, $requested_by === 'automatic' ? 1 : 0, $requested_by, $now, $requested_by, $requested_by],
    );
    return $changed > 0;
}

/** End requests that LinkedIn keeps failing; the posts stay in the rejected list. */
function pmir_end_failing_requests(): void
{
    global $wpdb;
    pmir_db_write("DELETE FROM {$wpdb->prefix}pmir_requests WHERE attempts >= %d", [PMIR_REQUEST_ATTEMPTS]);
}

/** Reset one failed or blocked job so the worker tries it again. */
function pmir_retry_job(string $urn): bool
{
    global $wpdb;
    $state = pmir_db_var("SELECT state FROM {$wpdb->prefix}pmir_jobs WHERE urn = %s", [$urn]);
    if (!in_array($state, ['failed', 'blocked'], true)) {
        return false;
    }
    pmir_db_write("UPDATE {$wpdb->prefix}pmir_images SET unavailable = 0 WHERE post_urn = %s", [$urn]);
    pmir_db_update(pmir_table('jobs'), [
        'state' => 'pending', 'attempts' => 0, 'error' => null, 'retry_at' => 0, 'last_progress' => time(),
    ], ['urn' => $urn]);
    return true;
}

/** Reset every failed and blocked job. Returns how many jobs were reset. */
function pmir_retry_all_jobs(): int
{
    global $wpdb;
    $urns = pmir_db_col("SELECT urn FROM {$wpdb->prefix}pmir_jobs WHERE state IN ('failed', 'blocked') ORDER BY urn");
    if ($urns === []) {
        return 0;
    }
    foreach ($urns as $urn) {
        pmir_db_write("UPDATE {$wpdb->prefix}pmir_images SET unavailable = 0 WHERE post_urn = %s", [(string) $urn]);
    }
    pmir_db_write(
        "UPDATE {$wpdb->prefix}pmir_jobs SET state = 'pending', attempts = 0, error = NULL, retry_at = 0, last_progress = %d
         WHERE state IN ('failed', 'blocked')",
        [time()],
    );
    return count($urns);
}

/** @param list<PmirPostRecord> $entries */
function pmir_record_seen(string $outcome, array $entries, int $now): void
{
    global $wpdb;
    foreach ($entries as $entry) {
        pmir_db_write(
            "INSERT INTO {$wpdb->prefix}pmir_seen_posts (urn, outcome, reason, first_seen, last_seen, seen)
             VALUES (%s, %s, %s, %d, %d, 1)
             ON DUPLICATE KEY UPDATE outcome = VALUES(outcome), reason = VALUES(reason),
                 last_seen = VALUES(last_seen), seen = seen + 1",
            [$entry->id, (string) $outcome, $entry->reason, (int) $now, (int) $now],
        );
    }
}

/** Record when a pending job first has all images, links and text in place. */
function pmir_mark_ready_if_done(mixed $urn): void
{
    global $wpdb;
    $job = pmir_db_row("SELECT links_ready, ready_at FROM {$wpdb->prefix}pmir_jobs WHERE urn = %s AND state = 'pending'", [$urn]);
    if ($job === null || (int) $job->links_ready === 0 || (int) $job->ready_at > 0) {
        return;
    }
    $waiting = (int) pmir_db_var("SELECT COUNT(*) FROM {$wpdb->prefix}pmir_images WHERE post_urn = %s AND attachment_id IS NULL", [$urn]);
    if ($waiting > 0) {
        return;
    }
    pmir_db_update(pmir_table('jobs'), ['ready_at' => time()], ['urn' => $urn, 'state' => 'pending', 'ready_at' => 0]);
}

function pmir_replace_operator_import(string $urn): void
{
    pmir_db_delete(pmir_table('images'), ['post_urn' => $urn]);
    pmir_db_delete(pmir_table('links'), ['post_urn' => $urn]);
    pmir_db_delete(pmir_table('jobs'), ['urn' => $urn]);
}

/** @param list<array{urn: string, alt: string}> $images */
function pmir_insert_post_images(string $urn, array $images): void
{
    $table = pmir_table('images');
    foreach ($images as $i => $image) {
        pmir_db_insert($table, [
            'post_urn' => $urn, 'position' => $i + 1, 'urn' => $image['urn'], 'alt' => $image['alt'],
        ]);
    }
}

function pmir_insert_post_links(string $urn, PmirParsedPost $parsed, bool $omit_trailing_people): int
{
    $links = pmir_table('links');
    $pending = 0;
    foreach (pmir_extract_links($parsed->commentary, $omit_trailing_people) as $i => $url) {
        $short = pmir_is_shortened_link($url);
        if ($short) {
            $pending++;
        }
        pmir_db_insert($links, [
            'post_urn' => $urn, 'position' => $i + 1, 'url' => $url,
            'destination' => $short ? null : pmir_clean_url($url), 'label' => $short ? null : $url, 'resolved' => $short ? 0 : 1,
        ]);
    }
    return $pending;
}

function pmir_insert_post_children(string $urn, PmirParsedPost $parsed, bool $omit_trailing_people): void
{
    pmir_insert_post_images($urn, $parsed->images);
    if (pmir_insert_post_links($urn, $parsed, $omit_trailing_people) === 0) {
        pmir_db_update(pmir_table('jobs'), ['links_ready' => 1], ['urn' => $urn]);
    }
}

/**
 * @param array<string, mixed> $entry
 * @param array<string, true> $person_requested
 */
function pmir_store_prepared_post(string $urn, array $entry, array $person_requested, bool $omit_trailing_people): string
{
    global $wpdb;
    $raw = $entry['raw'];
    $parsed = $entry['parsed'];
    $old_state = pmir_db_var("SELECT state FROM {$wpdb->prefix}pmir_jobs WHERE urn = %s", [$urn]);
    if (pmir_is_short_reshare($parsed, $urn, $person_requested, $old_state)) {
        return 'short';
    }
    if (isset($person_requested[$urn]) && $old_state === 'imported') {
        pmir_replace_operator_import($urn);
    }
    $inserted_now = pmir_db_write(
        "INSERT IGNORE INTO {$wpdb->prefix}pmir_jobs (urn, payload, published_ms, links_ready, last_progress) VALUES (%s, %s, %d, 0, %d)",
        [$urn, wp_json_encode($raw), (int) $parsed->published_ms, time()],
    );
    if ($inserted_now !== 0) {
        pmir_insert_post_children($urn, $parsed, $omit_trailing_people);
    }
    pmir_db_delete(pmir_table('seen_posts'), ['urn' => $urn]);
    pmir_db_delete(pmir_table('requests'), ['urn' => $urn]);
    return $inserted_now !== 0 ? 'inserted' : 'duplicate';
}

/**
 * @param list<array{urn: string, raw: mixed, parsed: PmirParsedPost}> $posts
 * @param array<string, true> $person_requested
 * @return array{inserted: int, short_reshares: list<PmirPostRecord>}
 */
function pmir_store_prepared_posts(array $posts, array $person_requested, bool $omit_trailing_people): array
{
    $inserted = 0;
    $short_reshares = [];
    foreach ($posts as $entry) {
        $urn = (string) $entry['urn'];
        $outcome = pmir_store_prepared_post($urn, $entry, $person_requested, $omit_trailing_people);
        if ($outcome === 'short') {
            $short_reshares[] = new PmirPostRecord($urn, PMIR_SHORT_RESHARE_REASON);
        } elseif ($outcome === 'inserted') {
            $inserted++;
        }
    }
    return ['inserted' => $inserted, 'short_reshares' => $short_reshares];
}

/**
 * @param array{rejected: list<PmirPostRecord>, skipped: list<PmirPostRecord>, short_reshares: list<PmirPostRecord>, not_found: list<string>, requested: array<string, true>, now: int} $context
 * @return list<PmirPostRecord>
 */
function pmir_record_prepare_seen(array $context): array
{
    $not_found_set = array_fill_keys($context['not_found'], true);
    $seen_rejected_requested = [];
    $seen_rejected = [];
    foreach ($context['rejected'] as $row) {
        $id = $row->id;
        if (isset($not_found_set[$id]) && isset($context['requested'][$id])) {
            $seen_rejected_requested[] = new PmirPostRecord($id, __('LinkedIn reports the requested post no longer exists', 'post-mirror'));
        } elseif (!isset($not_found_set[$id])) {
            $seen_rejected[] = $row;
        }
    }
    $all_skipped = array_merge($context['skipped'], $context['short_reshares']);
    pmir_record_seen('rejected', $seen_rejected_requested, $context['now']);
    pmir_record_seen('rejected', $seen_rejected, $context['now']);
    pmir_record_seen('skipped', $all_skipped, $context['now']);
    return $all_skipped;
}

/**
 * @param list<string> $not_found
 * @param list<PmirPostRecord> $all_skipped
 * @param list<PmirPostRecord> $permanent_rejected
 * @param array<string, true> $requested
 */
function pmir_delete_resolved_requests(array $not_found, array $all_skipped, array $permanent_rejected, array $requested): void
{
    $requests = pmir_table('requests');
    $clear = [];
    foreach ($not_found as $urn) {
        if (isset($requested[$urn])) {
            $clear[$urn] = true;
        }
    }
    foreach ($all_skipped as $entry) {
        $urn = $entry->id;
        if (isset($requested[$urn])) {
            $clear[$urn] = true;
        }
    }
    foreach ($permanent_rejected as $entry) {
        $urn = $entry->id;
        if (isset($requested[$urn])) {
            $clear[$urn] = true;
        }
    }
    foreach (array_keys($clear) as $urn) {
        pmir_db_delete($requests, ['urn' => (string) $urn]);
    }
}

function pmir_expire_image_urls(int $now): void
{
    global $wpdb;
    pmir_db_write(
        "UPDATE {$wpdb->prefix}pmir_images SET url = NULL, expires = NULL
         WHERE expires <= %d OR attachment_id IS NOT NULL",
        [$now + 30],
    );
}

/**
 * @param array{posts: list<array{urn: string, raw: mixed, parsed: PmirParsedPost}>, rejected: list<PmirPostRecord>, skipped: list<PmirPostRecord>, not_found: list<string>, transient: list<string>, person_requested: array<string, true>, requested: array<string, true>, omit_trailing_people: bool, now: int} $state
 * @return array{inserted: int, duplicates: int, all_skipped: list<PmirPostRecord>, missing: list<string>, request_rows: list<string>}
 */
function pmir_save_prepare_batch(array $state): array
{
    global $wpdb;
    pmir_db_begin();
    try {
        $stored = pmir_store_prepared_posts($state['posts'], $state['person_requested'], $state['omit_trailing_people']);
        $short_reshares = $stored['short_reshares'];
        $duplicates = count($state['posts']) - $stored['inserted'] - count($short_reshares);
        $all_skipped = pmir_record_prepare_seen([
            'rejected' => $state['rejected'], 'skipped' => $state['skipped'], 'short_reshares' => $short_reshares,
            'not_found' => $state['not_found'], 'requested' => $state['requested'], 'now' => $state['now'],
        ]);
        $transient_set = array_fill_keys(array_map('strval', $state['transient']), true);
        $permanent_rejected = array_values(array_filter($state['rejected'], static fn(PmirPostRecord $entry): bool => !isset($transient_set[$entry->id])));
        pmir_delete_resolved_requests($state['not_found'], $all_skipped, $permanent_rejected, $state['requested']);
        foreach ($state['transient'] as $urn) {
            pmir_request_post((string) $urn, 'automatic');
        }
        pmir_end_failing_requests();
        pmir_expire_image_urls($state['now']);
        foreach ($state['posts'] as $entry) {
            pmir_mark_ready_if_done((string) $entry['urn']);
        }
        $missing = pmir_db_col(
            "SELECT DISTINCT i.urn FROM {$wpdb->prefix}pmir_images i JOIN {$wpdb->prefix}pmir_jobs j ON j.urn = i.post_urn
             WHERE j.state = 'pending' AND i.attachment_id IS NULL AND i.url IS NULL
             ORDER BY i.urn LIMIT 200",
        );
        $request_rows = pmir_db_col("SELECT urn FROM {$wpdb->prefix}pmir_requests ORDER BY requested_at, urn LIMIT 200");
        pmir_db_commit();
    } catch (Throwable $e) {
        pmir_db_rollback();
        throw $e;
    }
    return [
        'inserted' => $stored['inserted'], 'duplicates' => $duplicates, 'all_skipped' => $all_skipped,
        'missing' => $missing, 'request_rows' => $request_rows,
    ];
}

/** Count one unavailable image answer and block posts after three strikes. */
function pmir_count_unavailable_image(mixed $urn, mixed $status): void
{
    global $wpdb;
    pmir_db_write(
        "UPDATE {$wpdb->prefix}pmir_images SET unavailable = unavailable + 1
         WHERE urn = %s AND attachment_id IS NULL
           AND post_urn IN (SELECT urn FROM {$wpdb->prefix}pmir_jobs WHERE state IN ('pending', 'ready'))",
        [(string) $urn],
    );
    $posts = pmir_db_col("SELECT DISTINCT post_urn FROM {$wpdb->prefix}pmir_images WHERE urn = %s AND unavailable >= 3", [(string) $urn]);
    $reason = sprintf(
        /* translators: 1: LinkedIn image URN, 2: LinkedIn status or error text. */
        __('block image: %1$s is unavailable (LinkedIn status %2$s)', 'post-mirror'),
        $urn,
        pmir_image_status_text($status),
    );
    foreach ($posts as $post_urn) {
        pmir_db_write(
            "UPDATE {$wpdb->prefix}pmir_jobs SET state = 'blocked', error = %s, retry_at = 0
             WHERE urn = %s AND state IN ('pending', 'ready')",
            [$reason, (string) $post_urn],
        );
    }
}

/** Defer every pending post waiting for this image instead of counting a strike. */
function pmir_defer_transient_image(mixed $urn, mixed $status, int $now): void
{
    global $wpdb;
    $reason = 'image: ' . $urn . ' is temporarily unavailable (LinkedIn status '
        . pmir_image_status_text($status) . ')';
    pmir_db_write(
        "UPDATE {$wpdb->prefix}pmir_jobs SET
            error = CASE WHEN error IS NULL OR error LIKE %s THEN %s ELSE error END,
            retry_at = GREATEST(retry_at, %d)
         WHERE state = 'pending' AND urn IN (
            SELECT post_urn FROM {$wpdb->prefix}pmir_images
            WHERE urn = %s AND attachment_id IS NULL AND url IS NULL
         )",
        ['image: % is temporarily unavailable (LinkedIn status %', $reason, (int) $now + 60, (string) $urn],
    );
}

function pmir_clear_transient_job_errors(): void
{
    global $wpdb;
    pmir_db_write(
        "UPDATE {$wpdb->prefix}pmir_jobs SET error = NULL, retry_at = 0
         WHERE state = 'pending' AND error LIKE %s AND NOT EXISTS (
            SELECT 1 FROM {$wpdb->prefix}pmir_images i
            WHERE i.post_urn = {$wpdb->prefix}pmir_jobs.urn AND i.attachment_id IS NULL AND i.url IS NULL
         )",
        ['image: % is temporarily unavailable (LinkedIn status %'],
    );
}

/**
 * @param list<array{urn: string, url: string, expires: int, alt: string|null}> $updates
 * @param list<array{0: string, 1: mixed}> $unavailable
 * @param list<array{0: string, 1: mixed}> $transient
 */
function pmir_apply_image_updates(array $updates, array $unavailable, array $transient, int $now): int
{
    global $wpdb;
    $supplied = 0;
    pmir_db_begin();
    try {
        foreach ($updates as $update) {
            $changed = pmir_db_write(
                "UPDATE {$wpdb->prefix}pmir_images i
                 SET i.url = %s, i.expires = %d,
                     i.alt = IF(i.alt IS NULL OR i.alt = '', %s, i.alt), i.unavailable = 0
                 WHERE i.urn = %s AND i.attachment_id IS NULL
                   AND EXISTS (
                       SELECT 1 FROM {$wpdb->prefix}pmir_jobs j
                       WHERE j.urn = i.post_urn AND j.state IN ('pending', 'ready')
                   )",
                [$update['url'], (int) $update['expires'], $update['alt'] === null ? '' : $update['alt'], $update['urn']],
            );
            if ($changed > 0) {
                pmir_db_write(
                    "UPDATE {$wpdb->prefix}pmir_jobs j JOIN {$wpdb->prefix}pmir_images i ON i.post_urn = j.urn
                     SET j.last_progress = %d
                     WHERE i.urn = %s AND i.attachment_id IS NULL AND j.state IN ('pending', 'ready')",
                    [$now, $update['urn']],
                );
            }
            $supplied += $changed;
        }
        foreach ($unavailable as [$urn, $status]) {
            pmir_count_unavailable_image($urn, $status);
        }
        foreach ($transient as [$urn, $status]) {
            pmir_defer_transient_image($urn, $status, $now);
        }
        pmir_expire_image_urls($now);
        pmir_clear_transient_job_errors();
        pmir_db_commit();
    } catch (Throwable $e) {
        pmir_db_rollback();
        throw $e;
    }
    return $supplied;
}

/** Count one worker attempt before its network work starts. */
function pmir_record_step_attempt(string $urn, int $attempt): void
{
    $last = $attempt >= PMIR_MAX_ATTEMPTS;
    pmir_db_update(pmir_table('jobs'), [
        'attempts' => $attempt, 'retry_at' => $last ? 0 : time() + min(60 * 2 ** ($attempt - 1), 3600),
        'state' => $last ? 'failed' : 'pending',
        'error' => __('The request was stopped before this step finished', 'post-mirror'),
    ], ['urn' => $urn]);
}

/** Forget the saved image rows and mark the job imported when its post already exists. */
function pmir_finish_existing_import(string $urn, int $wp_id): void
{
    pmir_db_delete(pmir_table('images'), ['post_urn' => $urn]);
    pmir_db_delete(pmir_table('links'), ['post_urn' => $urn]);
    pmir_db_update(pmir_table('jobs'), [
        'state' => 'imported', 'wp_id' => $wp_id, 'payload' => null, 'attempts' => 0,
        'retry_at' => 0, 'error' => null, 'last_progress' => time(),
    ], ['urn' => $urn]);
}

function pmir_store_image_attachment(string $post_urn, mixed $position, int $attachment_id): void
{
    pmir_db_update(pmir_table('images'), [
        'attachment_id' => $attachment_id, 'url' => null, 'expires' => null,
    ], ['post_urn' => $post_urn, 'position' => $position]);
}

function pmir_store_step_complete(string $urn, int $last_progress): void
{
    pmir_db_update(pmir_table('jobs'), [
        'attempts' => 0, 'retry_at' => 0, 'error' => null, 'state' => 'pending', 'last_progress' => $last_progress,
    ], ['urn' => $urn]);
}

function pmir_store_imported_job(string $urn, int $wp_id, int $last_progress): void
{
    pmir_db_update(pmir_table('jobs'), [
        'state' => 'imported', 'wp_id' => $wp_id, 'payload' => null, 'attempts' => 0,
        'retry_at' => 0, 'error' => null, 'last_progress' => $last_progress,
    ], ['urn' => $urn]);
}

function pmir_store_permanent_failure(string $urn, string $error): void
{
    pmir_db_update(pmir_table('jobs'), [
        'attempts' => PMIR_MAX_ATTEMPTS, 'retry_at' => 0, 'state' => 'failed', 'error' => $error,
    ], ['urn' => $urn]);
}

function pmir_store_job_error(string $urn, string $error): void
{
    pmir_db_update(pmir_table('jobs'), ['error' => $error], ['urn' => $urn]);
}

function pmir_reset_image_urls(string $post_urn): void
{
    global $wpdb;
    pmir_db_write("UPDATE {$wpdb->prefix}pmir_images SET url = NULL, expires = NULL WHERE post_urn = %s AND attachment_id IS NULL", [$post_urn]);
}

function pmir_store_link_spent(string $urn, int $spent_ms): void
{
    pmir_db_update(pmir_table('jobs'), ['links_spent_ms' => $spent_ms, 'links_started_ms' => 0], ['urn' => $urn]);
}

function pmir_store_link_started(string $urn, int $started_ms): void
{
    pmir_db_update(pmir_table('jobs'), ['links_started_ms' => $started_ms], ['urn' => $urn]);
}

function pmir_mark_links_ready(string $urn, bool $reset_started = false): void
{
    pmir_db_update(pmir_table('jobs'), $reset_started ? ['links_ready' => 1, 'links_started_ms' => 0] : ['links_ready' => 1], ['urn' => $urn]);
}

/** Finish every remaining link as its own address when the link budget is spent. */
function pmir_settle_remaining_links(string $urn): void
{
    global $wpdb;
    pmir_db_write("UPDATE {$wpdb->prefix}pmir_links SET destination = url, label = url, resolved = 1 WHERE post_urn = %s AND resolved = 0", [$urn]);
    pmir_mark_links_ready($urn, true);
}

function pmir_store_link_resolution(string $urn, mixed $position, string $destination, string $label, int $spent_ms): void
{
    pmir_db_update(pmir_table('links'), ['destination' => $destination, 'label' => $label, 'resolved' => 1], ['post_urn' => $urn, 'position' => $position]);
    pmir_db_update(pmir_table('jobs'), ['links_spent_ms' => $spent_ms, 'links_started_ms' => 0], ['urn' => $urn]);
}
