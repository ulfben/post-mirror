<?php

/**
 * The fetch, reconcile, report and retry-all commands in wp-admin.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin owns its queue tables and reads fresh state for these administrator actions.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from $wpdb->prefix and fixed suffixes; all values are prepared.

/** Register the Post Mirror command pages under Settings. */
function pmir_register_command_pages(): void
{
    add_submenu_page(
        'options-general.php',
        __('Post Mirror Lists', 'post-mirror'),
        __('Post Mirror Lists', 'post-mirror'),
        'manage_options',
        'post-mirror-lists',
        'pmir_render_lists_page',
    );
    add_submenu_page(
        'options-general.php',
        __('Post Mirror Reconcile', 'post-mirror'),
        __('Post Mirror Reconcile', 'post-mirror'),
        'manage_options',
        'post-mirror-reconcile',
        'pmir_render_reconcile_page',
    );
    add_submenu_page(
        'options-general.php',
        __('Post Mirror Report', 'post-mirror'),
        __('Post Mirror Report', 'post-mirror'),
        'manage_options',
        'post-mirror-report',
        'pmir_render_report_page',
    );
}

/**
 * A link to a Post Mirror page under Settings.
 *
 * @param array<string, mixed> $args
 */
function pmir_admin_page_url(mixed $page, array $args = []): string
{
    $url = admin_url('options-general.php?page=' . rawurlencode((string) $page));
    return $args !== [] ? add_query_arg($args, $url) : $url;
}

/** Keep a fetch command's result briefly for this user and redirect back. */
function pmir_set_fetch_result(mixed $kind, mixed $messages): void
{
    set_transient('pmir_fetch_results_' . get_current_user_id(), [
        'kind' => (string) $kind,
        'messages' => array_values(array_map('strval', (array) $messages)),
    ], 60);
}

/**
 * @param list<array{ok: bool, message: string}> $results
 */
function pmir_results_kind(array $results): string
{
    $any_bad = false;
    foreach ($results as $result) {
        if (pmir_is_falsy($result['ok'])) {
            $any_bad = true;
        }
    }
    if ($any_bad) {
        return 'warning';
    }
    return 'success';
}

/** The current admin page address, or an empty string outside a request. */
function pmir_referer_url(): string
{
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Presence check; sanitize_url(wp_unslash()) runs below.
    if (pmir_is_falsy($_SERVER['REQUEST_URI'] ?? null)) {
        return '';
    }
    return remove_query_arg('_wp_http_referer', home_url(sanitize_url(wp_unslash($_SERVER['REQUEST_URI']))));
}

/** Redirect back to the page that made the request, within wp-admin. */
function pmir_redirect_back(): void
{
    $target = wp_get_referer();
    $admin_path = (string) wp_parse_url(admin_url(), PHP_URL_PATH);
    if (!is_string($target) || pmir_is_falsy($target)
        || (strpos($target, admin_url()) !== 0 && ($admin_path === '' || strpos($target, $admin_path) !== 0))) {
        $target = pmir_admin_url();
    }
    wp_safe_redirect($target);
    exit;
}

/** A GET search form around WP_List_Table::search_box(), carrying the page and view. */
function pmir_render_search_form(mixed $page, mixed $view, WP_List_Table $table): void
{
    ?>
    <form method="get" action="<?php echo esc_url(admin_url('options-general.php')); ?>" class="pmir-search-form">
        <input type="hidden" name="page" value="<?php echo esc_attr((string) $page); ?>" />
        <input type="hidden" name="view" value="<?php echo esc_attr((string) $view); ?>" />
        <?php $table->search_box(__('Search posts', 'post-mirror'), 'pmir-list'); ?>
    </form>
    <?php
}

/** Show and clear the short-lived result of a fetch or retry action. */
function pmir_render_fetch_result(): void
{
    $key = 'pmir_fetch_results_' . get_current_user_id();
    $flash = get_transient($key);
    if (!is_array($flash) || pmir_is_falsy($flash['messages'] ?? null)) {
        return;
    }
    delete_transient($key);
    $kind = (string) ($flash['kind'] ?? 'warning');
    $classes = ['success' => 'notice-success', 'warning' => 'notice-warning', 'error' => 'notice-error'];
    $class = $classes[$kind] ?? 'notice-warning';
    echo '<div class="notice ' . esc_attr($class) . ' is-dismissible"><ul>';
    foreach ((array) $flash['messages'] as $message) {
        echo '<li>' . esc_html((string) $message) . '</li>';
    }
    echo '</ul></div>';
}

/** The form for fetching a post by URN or LinkedIn address. */
function pmir_render_fetch_form(): void
{
    ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="pmir-fetch-form">
        <input type="hidden" name="action" value="pmir_fetch_input" />
        <?php wp_nonce_field('pmir_fetch_input', 'pmir_fetch_input_nonce'); ?>
        <label for="pmir_fetch" class="screen-reader-text"><?php esc_html_e('Post URN or LinkedIn address', 'post-mirror'); ?></label>
        <input type="text" id="pmir_fetch" name="pmir_fetch" class="regular-text code"
            placeholder="urn:li:share:1234567890 or https://www.linkedin.com/feed/update/..." />
        <button type="submit" class="button"><?php esc_html_e('Fetch post', 'post-mirror'); ?></button>
    </form>
    <p class="description"><?php esc_html_e('Enter a post\'s URN or its LinkedIn address. An activity number cannot be used.', 'post-mirror'); ?></p>
    <?php
}

/** Fetch link for one post, for a list table's row actions. */
function pmir_fetch_link(mixed $urn): string
{
    $url = admin_url('admin-post.php?action=pmir_fetch_urn&urn=' . rawurlencode((string) $urn));
    return wp_nonce_url($url, 'pmir_fetch_' . $urn);
}

/** Retry link beside one failed or blocked post, for a list table's row actions. */
function pmir_retry_link(mixed $urn): string
{
    $url = admin_url('admin-post.php?action=pmir_retry&urn=' . rawurlencode((string) $urn));
    $referer = pmir_referer_url();
    if ($referer !== '') {
        $url = add_query_arg('_wp_http_referer', $referer, $url);
    }
    return wp_nonce_url($url, 'pmir_retry_' . $urn);
}

/** The button that retries every failed and blocked post. */
function pmir_retry_all_form(): void
{
    ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="pmir-retry-all">
        <input type="hidden" name="action" value="pmir_retry_all" />
        <?php wp_nonce_field('pmir_retry_all', 'pmir_retry_all_nonce'); ?>
        <?php wp_referer_field(); ?>
        <button type="submit" class="button"><?php esc_html_e('Retry all failed and blocked posts', 'post-mirror'); ?></button>
    </form>
    <?php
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
        pmir_db_write($wpdb->prepare("UPDATE {$wpdb->prefix}pmir_images SET unavailable = 0 WHERE post_urn = %s", (string) $urn));
    }
    pmir_db_write($wpdb->prepare(
        "UPDATE {$wpdb->prefix}pmir_jobs SET state = 'pending', attempts = 0, error = NULL, retry_at = 0, last_progress = %d
         WHERE state IN ('failed', 'blocked')",
        time(),
    ));
    return count($urns);
}

/** Apply a bulk action selected in one of the list tables. */
function pmir_handle_list_bulk(): void
{
    $method = sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? ''));
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Presence check; sanitize_key(wp_unslash()) runs after the capability check.
    if ($method !== 'POST' || pmir_is_falsy($_POST['pmir_table'] ?? null)) {
        return;
    }
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to do that.', 'post-mirror'), '', ['response' => 403]);
    }
    $which = sanitize_key(wp_unslash($_POST['pmir_table']));
    pmir_require_list_tables();
    $table = pmir_list_table_for($which);
    if ($table === null) {
        return;
    }
    check_admin_referer('bulk-' . $table->pmir_plural());
    $action = sanitize_key(wp_unslash($_POST['action'] ?? ''));
    if ($action === '' && isset($_POST['action2'])) {
        $action = sanitize_key(wp_unslash($_POST['action2']));
    }
    $raw_urns = isset($_POST['urn']) ? (array) map_deep(wp_unslash($_POST['urn']), 'sanitize_text_field') : [];
    $urns = pmir_bulk_urns($raw_urns);
    if ($urns === []) {
        pmir_set_fetch_result('error', [__('Select at least one post.', 'post-mirror')]);
        pmir_redirect_back();
    }
    if ($action === 'retry') {
        pmir_bulk_retry($urns);
    }
    if ($action === 'fetch') {
        pmir_bulk_fetch($urns);
    }
    pmir_set_fetch_result('warning', [__('Choose a bulk action first.', 'post-mirror')]);
    pmir_redirect_back();
}

/**
 * @param array<int|string, mixed> $raw_urns
 * @return list<string>
 */
function pmir_bulk_urns(array $raw_urns): array
{
    $urns = [];
    foreach ($raw_urns as $urn) {
        $urn = trim((string) $urn);
        if (preg_match(PMIR_POST_URN, $urn) === 1) {
            $urns[] = $urn;
        }
    }
    return $urns;
}

/** @param list<string> $urns */
function pmir_bulk_retry(array $urns): void
{
    $count = 0;
    foreach ($urns as $urn) {
        if (pmir_retry_job($urn)) {
            $count++;
        }
    }
    if ($count > 0) {
        pmir_schedule_work();
    }
    $message = $count > 0
        ? sprintf(
            /* translators: %d: number of posts. */
            _n('%d post was queued for retry.', '%d posts were queued for retry.', $count, 'post-mirror'),
            $count,
        )
        : __('None of the selected posts is failed or blocked.', 'post-mirror');
    pmir_set_fetch_result($count > 0 ? 'success' : 'warning', [$message]);
    pmir_redirect_back();
}

/** @param list<string> $urns */
function pmir_bulk_fetch(array $urns): void
{
    $results = [];
    foreach ($urns as $urn) {
        $results[] = pmir_fetch_post($urn);
    }
    pmir_set_fetch_result(pmir_results_kind($results), array_column($results, 'message'));
    pmir_redirect_back();
}

/** Fetch a post typed into the fetch field. */
function pmir_handle_fetch_input(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to do that.', 'post-mirror'), '', ['response' => 403]);
    }
    check_admin_referer('pmir_fetch_input', 'pmir_fetch_input_nonce');
    $value = isset($_POST['pmir_fetch']) ? sanitize_text_field(wp_unslash($_POST['pmir_fetch'])) : '';
    $parsed = pmir_parse_fetch_input($value);
    if ($parsed['error'] !== '' || $parsed['urn'] === null) {
        pmir_set_fetch_result('error', [$parsed['error']]);
        pmir_redirect_back();
    }
    $result = pmir_fetch_post((string) $parsed['urn']);
    pmir_set_fetch_result($result['ok'] ? 'success' : 'warning', [$result['message']]);
    pmir_redirect_back();
}

/** Fetch one post from the button beside a list row. */
function pmir_handle_fetch_urn(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to do that.', 'post-mirror'), '', ['response' => 403]);
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- check_admin_referer() below verifies the _wpnonce query argument.
    $urn = isset($_REQUEST['urn']) ? sanitize_text_field(wp_unslash($_REQUEST['urn'])) : '';
    check_admin_referer('pmir_fetch_' . $urn);
    if (preg_match(PMIR_POST_URN, $urn) !== 1) {
        pmir_set_fetch_result('error', [__('Not a LinkedIn post URN (expected urn:li:share or urn:li:ugcPost)', 'post-mirror')]);
        pmir_redirect_back();
    }
    $result = pmir_fetch_post($urn);
    pmir_set_fetch_result($result['ok'] ? 'success' : 'warning', [$result['message']]);
    pmir_redirect_back();
}

/** Retry every failed and blocked post. */
function pmir_handle_retry_all(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to do that.', 'post-mirror'), '', ['response' => 403]);
    }
    check_admin_referer('pmir_retry_all', 'pmir_retry_all_nonce');
    $count = pmir_retry_all_jobs();
    if ($count > 0) {
        pmir_schedule_work();
    }
    $message = $count > 0
        ? sprintf(
            /* translators: %d: number of posts. */
            _n('%d post was queued for retry.', '%d posts were queued for retry.', $count, 'post-mirror'),
            $count,
        )
        : __('No failed or blocked posts to retry.', 'post-mirror');
    pmir_set_fetch_result($count > 0 ? 'success' : 'warning', [$message]);
    pmir_redirect_back();
}

/** Reconcile page: the four differences between the queue and WordPress. */
function pmir_render_reconcile_page(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to view this page.', 'post-mirror'), '', ['response' => 403]);
    }
    nocache_headers();
    pmir_require_list_tables();
    $report = pmir_reconcile();
    $sections = [
        'missing' => __('Missing from WordPress', 'post-mirror'),
        'in_trash' => __('In the WordPress trash', 'post-mirror'),
        'reassigned' => __('WordPress ID now belongs to another source', 'post-mirror'),
        'unknown_imports' => __('Finished imports the queue does not know', 'post-mirror'),
    ];
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view; no action is taken.
    $view = isset($_GET['view']) ? sanitize_key(wp_unslash($_GET['view'])) : 'missing';
    if (!isset($sections[$view])) {
        $view = 'missing';
    }
    $table = new Pmir_Reconcile_Table($view, $report[$view], $report['counts']);
    $table->prepare_items();
    ?>
    <div class="wrap">
        <h1><?php esc_html_e('Post Mirror Reconcile', 'post-mirror'); ?></h1>
        <p><?php esc_html_e('This page compares the import queue with WordPress and changes nothing. Use Fetch to request a post again.', 'post-mirror'); ?></p>
        <p><a href="<?php echo esc_url(pmir_admin_url()); ?>"><?php esc_html_e('Back to Post Mirror settings', 'post-mirror'); ?></a></p>
        <?php pmir_render_fetch_result(); ?>
        <h2><?php esc_html_e('Fetch a post', 'post-mirror'); ?></h2>
        <?php pmir_render_fetch_form(); ?>
        <h2><?php echo esc_html($sections[$view]); ?></h2>
        <?php $table->views(); ?>
        <?php pmir_render_search_form('post-mirror-reconcile', $view, $table); ?>
        <form method="post" action="<?php echo esc_url(pmir_admin_page_url('post-mirror-reconcile', ['view' => $view])); ?>">
            <input type="hidden" name="pmir_table" value="<?php echo esc_attr('reconcile_' . $view); ?>" />
            <?php $table->display(); ?>
        </form>
    </div>
    <?php
}

/** Lists page: failed and blocked, skipped, rejected and requested posts, one list at a time. */
function pmir_render_lists_page(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to view this page.', 'post-mirror'), '', ['response' => 403]);
    }
    nocache_headers();
    pmir_require_list_tables();
    $titles = [
        'problems' => __('Posts that failed or are blocked', 'post-mirror'),
        'skipped' => __('Skipped posts', 'post-mirror'),
        'rejected' => __('Rejected posts', 'post-mirror'),
        'requests' => __('Requested posts', 'post-mirror'),
    ];
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view; no action is taken.
    $view = isset($_GET['view']) ? sanitize_key(wp_unslash($_GET['view'])) : 'problems';
    if (!isset($titles[$view])) {
        $view = 'problems';
    }
    $table = pmir_list_table_for($view);
    if ($table === null) {
        return;
    }
    $table->prepare_items();
    ?>
    <div class="wrap">
        <h1><?php esc_html_e('Post Mirror Lists', 'post-mirror'); ?></h1>
        <p><a href="<?php echo esc_url(pmir_admin_url()); ?>"><?php esc_html_e('Back to Post Mirror settings', 'post-mirror'); ?></a></p>
        <?php pmir_render_fetch_result(); ?>
        <h2><?php echo esc_html($titles[$view]); ?></h2>
        <?php $table->views(); ?>
        <?php pmir_render_search_form('post-mirror-lists', $view, $table); ?>
        <?php if ($view === 'problems') : ?>
            <?php pmir_retry_all_form(); ?>
        <?php endif; ?>
        <form method="post" action="<?php echo esc_url(pmir_admin_page_url('post-mirror-lists', ['view' => $view])); ?>">
            <input type="hidden" name="pmir_table" value="<?php echo esc_attr($view); ?>" />
            <?php $table->display(); ?>
        </form>
    </div>
    <?php
}

/** Report page: counts of every post seen and the reasons for skipped and rejected posts. */
function pmir_render_report_page(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to view this page.', 'post-mirror'), '', ['response' => 403]);
    }
    nocache_headers();
    pmir_require_list_tables();
    $report = pmir_report();
    $counts = [
        'total' => __('Seen posts', 'post-mirror'),
        'imported' => __('Imported', 'post-mirror'),
        'failed' => __('Failed', 'post-mirror'),
        'blocked' => __('Blocked', 'post-mirror'),
        'pending' => __('Pending', 'post-mirror'),
        'processing' => __('Processing', 'post-mirror'),
        'rejected' => __('Rejected', 'post-mirror'),
        'skipped' => __('Skipped', 'post-mirror'),
    ];
    $titles = [
        'reasons_rejected' => __('Rejected reasons', 'post-mirror'),
        'reasons_skipped' => __('Skipped reasons', 'post-mirror'),
        'skipped_reshares' => __('Skipped reshares', 'post-mirror'),
    ];
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view; no action is taken.
    $view = isset($_GET['view']) ? sanitize_key(wp_unslash($_GET['view'])) : 'reasons_rejected';
    if (!isset($titles[$view])) {
        $view = 'reasons_rejected';
    }
    if ($view === 'reasons_rejected') {
        $table = new Pmir_Reasons_Table('rejected');
    } elseif ($view === 'reasons_skipped') {
        $table = new Pmir_Reasons_Table('skipped');
    } else {
        $table = new Pmir_Seen_Table('skipped', [PMIR_SHORT_RESHARE_REASON, PMIR_LEGACY_RESHARE_REASON]);
    }
    $table->prepare_items();
    ?>
    <div class="wrap">
        <h1><?php esc_html_e('Post Mirror Report', 'post-mirror'); ?></h1>
        <p><a href="<?php echo esc_url(pmir_admin_url()); ?>"><?php esc_html_e('Back to Post Mirror settings', 'post-mirror'); ?></a></p>
        <?php pmir_render_fetch_result(); ?>
        <h2><?php esc_html_e('Every post seen', 'post-mirror'); ?></h2>
        <table class="widefat striped" style="max-width: 30em">
            <tbody>
                <?php foreach ($counts as $key => $label) : ?>
                    <tr>
                        <th scope="row"><?php echo esc_html($label); ?></th>
                        <td><?php echo esc_html((string) $report[$key]); ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <h2><?php esc_html_e('Fetch a post', 'post-mirror'); ?></h2>
        <?php pmir_render_fetch_form(); ?>
        <h2><?php echo esc_html($titles[$view]); ?></h2>
        <?php $table->views(); ?>
        <?php pmir_render_search_form('post-mirror-report', $view, $table); ?>
        <?php if ($view === 'skipped_reshares') : ?>
            <form method="post" action="<?php echo esc_url(pmir_admin_page_url('post-mirror-report', ['view' => $view])); ?>">
                <input type="hidden" name="pmir_table" value="skipped" />
                <?php $table->display(); ?>
            </form>
        <?php else : ?>
            <?php $table->display(); ?>
        <?php endif; ?>
    </div>
    <?php
}
