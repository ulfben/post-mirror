<?php
/**
 * Settings, status, and administrative actions.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin owns its queue tables and reads fresh state for each worker step.

/** Load WordPress's list table and the plugin's subclasses when an admin page needs them. */
function pmir_require_list_tables(): void
{
    if (!class_exists('WP_List_Table')) {
        require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
    }
    if (!function_exists('convert_to_screen')) {
        require_once ABSPATH . 'wp-admin/includes/template.php';
    }
    if (!class_exists('Pmir_List_Table')) {
        require_once __DIR__ . '/lists.php';
    }
}

/** Register the page under Settings. */
function pmir_admin_menu(): void
{
    add_options_page(__('Post Mirror', 'post-mirror'), __('Post Mirror', 'post-mirror'), 'manage_options', 'post-mirror', 'pmir_render_settings_page');
}

/**
 * The settings page address, optionally with query arguments.
 *
 * @param array<string, mixed> $args
 */
function pmir_admin_url(array $args = []): string
{
    $url = admin_url('options-general.php?page=post-mirror');
    return $args !== [] ? add_query_arg($args, $url) : $url;
}

/** Tell administrators in wp-admin when work is stuck. */
function pmir_admin_notice(): void
{
    if (!current_user_can('manage_options')) {
        return;
    }
    $health = pmir_health();
    if ($health['messages'] === []) {
        return;
    }
    $url = pmir_admin_url();
    echo '<div class="notice notice-error"><p><strong>' . esc_html__('Post Mirror', 'post-mirror') . '</strong></p>';
    foreach ($health['messages'] as $message) {
        echo '<p>' . esc_html($message) . ' <a href="' . esc_url($url) . '">'
            . esc_html__('Open Post Mirror settings', 'post-mirror') . '</a></p>';
    }
    echo '</div>';
}

/** Accept an organisation number or a full URN and return the canonical URN, or null. */
function pmir_normalize_organization(mixed $value): ?string
{
    $value = trim((string) $value);
    if (preg_match('/^(?:urn:li:organization:)?([0-9]+)$/i', $value, $matches) !== 1) {
        return null;
    }
    return 'urn:li:organization:' . $matches[1];
}

/** A message describing the settings still needed before importing, or an empty string. */
function pmir_setup_message(): string
{
    $missing = [];
    if (pmir_normalize_organization(get_option('pmir_organization')) === null) {
        $missing[] = __('the LinkedIn organisation', 'post-mirror');
    }
    $author = (int) get_option('pmir_author', 0);
    if ($author <= 0 || get_userdata($author) === false) {
        $missing[] = __('an existing post author', 'post-mirror');
    }
    if ($missing === []) {
        return '';
    }
    $missing_text = count($missing) === 2
        ? sprintf(
            /* translators: 1: missing setting, 2: missing setting. */
            __('%1$s and %2$s', 'post-mirror'),
            $missing[0],
            $missing[1],
        )
        : reset($missing);
    return sprintf(
        /* translators: %s: missing settings. */
        __('Post Mirror is not set up: set %s in Settings > Post Mirror before importing.', 'post-mirror'),
        $missing_text,
    );
}

/** Register the settings, section and fields with WordPress. */
function pmir_register_settings(): void
{
    register_setting('post-mirror', 'pmir_organization', [
        'sanitize_callback' => 'pmir_sanitize_organization',
    ]);
    register_setting('post-mirror', 'pmir_author', [
        'sanitize_callback' => 'pmir_sanitize_author',
    ]);
    register_setting('post-mirror', 'pmir_category', [
        'sanitize_callback' => 'pmir_sanitize_category',
    ]);
    register_setting('post-mirror', 'pmir_tag', [
        'sanitize_callback' => 'pmir_sanitize_tag',
    ]);
    register_setting('post-mirror', 'pmir_omit_trailing_people', [
        'sanitize_callback' => 'pmir_sanitize_omit_trailing_people',
    ]);
    add_settings_section('pmir_settings', '', '__return_false', 'post-mirror');
    add_settings_field('pmir_organization', esc_html__('Organisation', 'post-mirror'), 'pmir_render_organization_field', 'post-mirror', 'pmir_settings', ['label_for' => 'pmir_organization']);
    add_settings_field('pmir_author', esc_html__('Author', 'post-mirror'), 'pmir_render_author_field', 'post-mirror', 'pmir_settings', ['label_for' => 'pmir_author']);
    add_settings_field('pmir_category', esc_html__('Category', 'post-mirror'), 'pmir_render_category_field', 'post-mirror', 'pmir_settings', ['label_for' => 'pmir_category']);
    add_settings_field('pmir_tag', esc_html__('Tag', 'post-mirror'), 'pmir_render_tag_field', 'post-mirror', 'pmir_settings', ['label_for' => 'pmir_tag']);
    add_settings_field('pmir_omit_trailing_people', esc_html__('Trailing people', 'post-mirror'), 'pmir_render_omit_trailing_people_field', 'post-mirror', 'pmir_settings');
}

function pmir_sanitize_organization(mixed $value): string
{
    $organization = pmir_normalize_organization($value);
    if ($organization === null) {
        add_settings_error('post-mirror', 'pmir_organization', __('Organisation must be a number or a full urn:li:organization:<number> URN.', 'post-mirror'));
        return (string) get_option('pmir_organization', '');
    }
    return $organization;
}

function pmir_sanitize_author(mixed $value): int
{
    $author = absint($value);
    if ($author <= 0 || get_userdata($author) === false) {
        add_settings_error('post-mirror', 'pmir_author', esc_html__('Choose an author who exists on this site.', 'post-mirror'));
        return (int) get_option('pmir_author', 0);
    }
    return $author;
}

function pmir_sanitize_category(mixed $value): int
{
    $category = absint($value);
    if ($category > 0 && term_exists($category, 'category') === null) {
        add_settings_error('post-mirror', 'pmir_category', esc_html__('The chosen category does not exist.', 'post-mirror'));
        return (int) get_option('pmir_category', 0);
    }
    return $category;
}

function pmir_sanitize_tag(mixed $value): int
{
    $tag = absint($value);
    if ($tag > 0 && term_exists($tag, 'post_tag') === null) {
        add_settings_error('post-mirror', 'pmir_tag', esc_html__('The chosen tag does not exist.', 'post-mirror'));
        return (int) get_option('pmir_tag', 0);
    }
    return $tag;
}

function pmir_sanitize_omit_trailing_people(mixed $value): string
{
    return (string) $value === '0' ? '0' : '1';
}

function pmir_render_organization_field(): void
{
    ?>
    <input type="text" id="pmir_organization" name="pmir_organization" class="regular-text"
        value="<?php echo esc_attr((string) get_option('pmir_organization', '')); ?>" />
    <p class="description"><?php echo esc_html__('The LinkedIn organisation number, or the full urn:li:organization:<number> URN.', 'post-mirror'); ?></p>
    <?php
}

function pmir_render_author_field(): void
{
    $author = (int) get_option('pmir_author', 0);
    $users = get_users(['capability' => 'edit_posts', 'orderby' => 'display_name']);
    ?>
    <select id="pmir_author" name="pmir_author">
        <option value="0"><?php echo esc_html__('Select an author', 'post-mirror'); ?></option>
        <?php foreach ($users as $user_row) : ?>
            <option value="<?php echo esc_attr((string) $user_row->ID); ?>"<?php
            if ($author === (int) $user_row->ID) {
                echo ' selected="selected"';
            }
            ?>><?php echo esc_html($user_row->display_name); ?></option>
        <?php endforeach; ?>
    </select>
    <p class="description"><?php echo esc_html__('Imported posts are saved as drafts and then left Pending Review under this author.', 'post-mirror'); ?></p>
    <?php
}

function pmir_render_category_field(): void
{
    $category = (int) get_option('pmir_category', 0);
    $categories = taxonomy_exists('category') ? get_terms(['taxonomy' => 'category', 'hide_empty' => false]) : [];
    if (is_wp_error($categories)) {
        $categories = [];
    }
    ?>
    <select id="pmir_category" name="pmir_category">
        <option value="0"><?php echo esc_html__('None', 'post-mirror'); ?></option>
        <?php foreach ($categories as $term) : ?>
            <option value="<?php echo esc_attr((string) $term->term_id); ?>"<?php
            if ($category === (int) $term->term_id) {
                echo ' selected="selected"';
            }
            ?>><?php echo esc_html($term->name); ?></option>
        <?php endforeach; ?>
    </select>
    <p class="description"><?php echo esc_html__('Optional. Applied to every imported post.', 'post-mirror'); ?></p>
    <?php
}

function pmir_render_tag_field(): void
{
    $tag = (int) get_option('pmir_tag', 0);
    $tags = taxonomy_exists('post_tag') ? get_terms(['taxonomy' => 'post_tag', 'hide_empty' => false]) : [];
    if (is_wp_error($tags)) {
        $tags = [];
    }
    ?>
    <select id="pmir_tag" name="pmir_tag">
        <option value="0"><?php echo esc_html__('None', 'post-mirror'); ?></option>
        <?php foreach ($tags as $term) : ?>
            <option value="<?php echo esc_attr((string) $term->term_id); ?>"<?php
            if ($tag === (int) $term->term_id) {
                echo ' selected="selected"';
            }
            ?>><?php echo esc_html($term->name); ?></option>
        <?php endforeach; ?>
    </select>
    <p class="description"><?php echo esc_html__('Optional. Applied to every imported post.', 'post-mirror'); ?></p>
    <?php
}

function pmir_render_omit_trailing_people_field(): void
{
    $omit_trailing_people = (bool) get_option('pmir_omit_trailing_people', '1');
    ?>
    <input type="hidden" name="pmir_omit_trailing_people" value="1" />
    <label for="pmir_keep_trailing_people">
        <input type="checkbox" id="pmir_keep_trailing_people" name="pmir_omit_trailing_people" value="0"<?php
        if (!$omit_trailing_people) {
            echo ' checked="checked"';
        }
    ?> />
        <?php echo esc_html__('Keep trailing paragraphs that only tag people', 'post-mirror'); ?>
    </label>
    <p class="description"><?php echo esc_html__('When unchecked (the default), a trailing paragraph that only tags people is left out of imported posts.', 'post-mirror'); ?></p>
    <?php
}

/** Replace the Make token. Only its hash is stored; the new token is returned once. */
function pmir_generate_token(): string
{
    $token = wp_generate_password(48, false, false);
    update_option('pmir_token_hash', wp_fast_hash($token), false);
    return $token;
}

/** Reset one failed or blocked job so the worker tries it again. */
function pmir_retry_job(string $urn): bool
{
    global $wpdb;
    $jobs = pmir_table('jobs');
    $state = pmir_db_var($wpdb->prepare(
        "SELECT state FROM {$wpdb->prefix}pmir_jobs WHERE urn = %s",
        $urn,
    ));
    if (!in_array($state, ['failed', 'blocked'], true)) {
        return false;
    }
    pmir_db_write($wpdb->prepare(
        "UPDATE {$wpdb->prefix}pmir_images SET unavailable = 0 WHERE post_urn = %s",
        $urn,
    ));
    pmir_db_update($jobs, [
        'state' => 'pending',
        'attempts' => 0,
        'error' => null,
        'retry_at' => 0,
        'last_progress' => time(),
    ], ['urn' => $urn]);
    return true;
}

/** Create a new Make token. */
function pmir_handle_new_token(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to do that.', 'post-mirror'), '', ['response' => 403]);
    }
    check_admin_referer('pmir_new_token', 'pmir_new_token_nonce');
    $token = pmir_generate_token();
    nocache_headers();
    pmir_render_settings_page($token);
    exit;
}

/** Retry one failed or blocked post and schedule a worker. */
function pmir_handle_retry(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to do that.', 'post-mirror'), '', ['response' => 403]);
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- check_admin_referer() below verifies the _wpnonce query argument.
    $urn = isset($_REQUEST['urn']) ? sanitize_text_field(wp_unslash($_REQUEST['urn'])) : '';
    check_admin_referer('pmir_retry_' . $urn);
    if (preg_match(PMIR_POST_URN, $urn) !== 1 || !pmir_retry_job($urn)) {
        pmir_set_fetch_result('error', [__('That post is no longer failed or blocked.', 'post-mirror')]);
        pmir_redirect_back();
    }
    pmir_schedule_work();
    pmir_set_fetch_result('success', [__('The post was queued for retry.', 'post-mirror')]);
    pmir_redirect_back();
}

/** Local date and time for an ISO string or Unix timestamp. */
function pmir_admin_time(mixed $value): string
{
    $timestamp = is_numeric($value) ? (int) $value : strtotime((string) $value);
    $date = $timestamp > 0 ? wp_date('Y-m-d H:i:s', $timestamp) : '';
    return is_string($date) && $date !== '' ? $date : '—';
}

/** Print the settings and status page. */
function pmir_render_settings_page(mixed $new_token = ''): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to view this page.', 'post-mirror'), '', ['response' => 403]);
    }
    nocache_headers();
    pmir_require_list_tables();
    $status = pmir_route_status();
    $health = $status['health'];
    $new_token = is_string($new_token) ? $new_token : '';
    $scheme = wp_parse_url(get_option('home'), PHP_URL_SCHEME);
    $scheme = is_string($scheme) ? $scheme : null;
    $prepare_url = set_url_scheme(rest_url('post-mirror/v1/prepare'), $scheme);
    $images_url = set_url_scheme(rest_url('post-mirror/v1/images'), $scheme);
    $status_url = set_url_scheme(rest_url('post-mirror/v1/status'), $scheme);
    $token_set = (string) get_option('pmir_token_hash') !== '';
    $list_counts = pmir_list_view_counts();
    $state_labels = [
        'pending' => __('Pending', 'post-mirror'),
        'imported' => __('Imported', 'post-mirror'),
        'failed' => __('Failed', 'post-mirror'),
        'blocked' => __('Blocked', 'post-mirror'),
        'skipped' => __('Skipped', 'post-mirror'),
        'rejected' => __('Rejected', 'post-mirror'),
        'requests' => __('Requested', 'post-mirror'),
    ];
    $rows = pmir_queue_rows($status, $list_counts, $state_labels);
    ?>
    <div class="wrap">
        <h1><?php echo esc_html__('Post Mirror', 'post-mirror'); ?></h1>

        <?php if (pmir_site_needs_https()) : ?>
            <div class="notice notice-warning">
                <p><strong><?php echo esc_html__('Post Mirror', 'post-mirror'); ?></strong></p>
                <p><?php echo esc_html(pmir_https_warning()); ?></p>
            </div>
        <?php endif; ?>

        <?php if ($health['messages'] !== []) : ?>
            <div class="notice notice-error">
                <p><strong><?php echo esc_html__('Post Mirror needs attention', 'post-mirror'); ?></strong></p>
                <ul>
                    <?php foreach ($health['messages'] as $message) : ?>
                        <li><?php echo esc_html($message); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php settings_errors(); ?>

        <?php pmir_render_fetch_result(); ?>

        <?php if ($new_token !== '') : ?>
            <div class="notice notice-success">
                <p><strong><?php echo esc_html__('New Make token', 'post-mirror'); ?></strong></p>
                <p><?php echo esc_html__('Copy this token now. It is shown once, only its hash is stored, and the old token no longer works.', 'post-mirror'); ?></p>
                <p><label for="pmir_new_token"><?php echo esc_html__('Token', 'post-mirror'); ?></label>
                <input type="text" id="pmir_new_token" name="pmir_new_token" readonly="readonly" class="large-text code" value="<?php echo esc_attr($new_token); ?>" /></p>
            </div>
        <?php endif; ?>

        <h2><?php echo esc_html__('Settings', 'post-mirror'); ?></h2>
        <form method="post" action="options.php">
            <?php settings_fields('post-mirror'); ?>
            <?php do_settings_sections('post-mirror'); ?>
            <?php submit_button(); ?>
        </form>

        <h2><?php echo esc_html__('Make token', 'post-mirror'); ?></h2>
        <p><?php echo $token_set
            ? esc_html__('A Make token is set.', 'post-mirror')
            : esc_html__('No Make token is set yet. Create one and paste it into Make.', 'post-mirror'); ?></p>
        <p><?php echo esc_html__('Creating a new token immediately stops the old token from working. The new token is shown once.', 'post-mirror'); ?></p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="pmir_new_token" />
            <?php wp_nonce_field('pmir_new_token', 'pmir_new_token_nonce'); ?>
            <button type="submit" class="button"><?php echo esc_html__('Create a new token', 'post-mirror'); ?></button>
        </form>

        <h2><?php echo esc_html__('Addresses for Make', 'post-mirror'); ?></h2>
        <p><?php echo esc_html__('Paste these two addresses into Make. The status address is for checking the connection.', 'post-mirror'); ?></p>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><label for="pmir_prepare_url"><?php echo esc_html__('Prepare', 'post-mirror'); ?></label></th>
                <td><input type="text" readonly="readonly" id="pmir_prepare_url" class="large-text code" value="<?php echo esc_attr($prepare_url); ?>" /></td>
            </tr>
            <tr>
                <th scope="row"><label for="pmir_images_url"><?php echo esc_html__('Images', 'post-mirror'); ?></label></th>
                <td><input type="text" readonly="readonly" id="pmir_images_url" class="large-text code" value="<?php echo esc_attr($images_url); ?>" /></td>
            </tr>
            <tr>
                <th scope="row"><label for="pmir_status_url"><?php echo esc_html__('Status', 'post-mirror'); ?></label></th>
                <td><input type="text" readonly="readonly" id="pmir_status_url" class="large-text code" value="<?php echo esc_attr($status_url); ?>" /></td>
            </tr>
        </table>

        <h2><?php echo esc_html__('Commands', 'post-mirror'); ?></h2>
        <p>
            <a class="button" href="<?php echo esc_url(pmir_admin_page_url('post-mirror-reconcile')); ?>"><?php esc_html_e('Reconcile with WordPress', 'post-mirror'); ?></a>
            <a class="button" href="<?php echo esc_url(pmir_admin_page_url('post-mirror-report')); ?>"><?php esc_html_e('Report', 'post-mirror'); ?></a>
            <a class="button" href="<?php echo esc_url(admin_url('site-health.php')); ?>"><?php esc_html_e('Site Health', 'post-mirror'); ?></a>
        </p>
        <p><?php esc_html_e('Reconcile lists posts that are missing from WordPress, in the trash, reassigned to another source, or unknown to the queue. Report counts every post seen and groups the reasons for skipped and rejected posts.', 'post-mirror'); ?></p>
        <h3><?php esc_html_e('Fetch a post', 'post-mirror'); ?></h3>
        <?php pmir_render_fetch_form(); ?>

        <h2><?php echo esc_html__('Status', 'post-mirror'); ?></h2>
        <p>
            <?php echo esc_html(pmir_last_run_message($status['last_run'])); ?>
        </p>
        <p>
            <?php
    $last_asked = $status['last_asked'];
    echo !pmir_is_falsy($last_asked)
        ? esc_html(sprintf(
            /* translators: %s: date and time. */
            __('Work last asked for: %s.', 'post-mirror'),
            pmir_admin_time($last_asked),
        ))
        : esc_html__('Work has not been asked for yet.', 'post-mirror');
    ?>
        </p>
        <table class="widefat striped" style="max-width: 30em">
            <thead><tr><th><?php echo esc_html__('Queue', 'post-mirror'); ?></th><th><?php echo esc_html__('Count', 'post-mirror'); ?></th></tr></thead>
            <tbody>
                <?php foreach ($rows as $state => $count) : ?>
                    <tr>
                        <td><?php echo esc_html($state_labels[$state] ?? (string) $state); ?></td>
                        <td><?php echo esc_html((string) $count); ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr>
                    <td><?php echo esc_html__('Images waiting', 'post-mirror'); ?></td>
                    <td><?php echo esc_html((string) $status['images_waiting']); ?></td>
                </tr>
            </tbody>
        </table>
        <p>
            <a class="button" href="<?php echo esc_url(pmir_admin_page_url('post-mirror-lists')); ?>"><?php esc_html_e('Open the failed, skipped, rejected and requested lists', 'post-mirror'); ?></a>
        </p>
    </div>
    <?php
}

/**
 * @param array<string, mixed> $status
 * @param array{skipped: int, rejected: int, requests: int} $list_counts
 * @param array<string, string> $state_labels
 * @return array<string, int>
 */
function pmir_queue_rows(array $status, array $list_counts, array $state_labels): array
{
    $counts = (array) $status['counts'];
    $rows = [];
    foreach ($state_labels as $state => $label) {
        $rows[$state] = (int) ($counts[$state] ?? 0);
    }
    foreach ($counts as $state => $count) {
        if (!isset($rows[$state])) {
            $rows[$state] = (int) $count;
        }
    }
    $rows['skipped'] = $list_counts['skipped'];
    $rows['rejected'] = $list_counts['rejected'];
    $rows['requests'] = $list_counts['requests'];
    return $rows;
}

function pmir_last_run_message(mixed $last_run): string
{
    if (is_array($last_run) && !pmir_is_falsy($last_run['at'] ?? null)) {
        return sprintf(
            /* translators: 1: date and time, 2: number of steps, 3: seconds taken. */
            __('Last worker run: %1$s (%2$d steps, %3$ss).', 'post-mirror'),
            pmir_admin_time((int) $last_run['at']),
            (int) ($last_run['steps'] ?? 0),
            (float) ($last_run['seconds'] ?? 0),
        );
    }
    return __('Last worker run: never.', 'post-mirror');
}
