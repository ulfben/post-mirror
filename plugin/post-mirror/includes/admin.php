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
    $hook = add_options_page(__('Post Mirror', 'post-mirror'), __('Post Mirror', 'post-mirror'), 'manage_options', 'post-mirror', 'pmir_render_admin_page');
    if (is_string($hook)) {
        add_action('load-' . $hook, 'pmir_handle_new_token');
    }
}

/**
 * The Post Mirror page address, optionally for a tab and with query arguments.
 *
 * @param string $tab The tab slug; the default settings tab is left out of the address.
 * @param array<string, mixed> $args
 */
function pmir_admin_url(string $tab = 'settings', array $args = []): string
{
    if ($tab !== 'settings') {
        $args = ['tab' => $tab] + $args;
    }
    $url = admin_url('options-general.php?page=post-mirror');
    return $args !== [] ? add_query_arg($args, $url) : $url;
}

/**
 * The tabs on the Post Mirror page.
 *
 * @return array<string, string>
 */
function pmir_admin_tabs(): array
{
    return [
        'settings' => __('Settings', 'post-mirror'),
        'not-imported' => __('Not imported', 'post-mirror'),
        'reconcile' => __('Reconcile', 'post-mirror'),
    ];
}

/** The requested tab, or settings when it is missing or unknown. */
function pmir_current_tab(): string
{
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection; no action is taken.
    $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'settings';
    $tabs = pmir_admin_tabs();
    return isset($tabs[$tab]) ? $tab : 'settings';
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
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_dropdown_users() builds escaped markup.
    echo wp_dropdown_users([
        'capability' => 'edit_posts',
        'name' => 'pmir_author',
        'id' => 'pmir_author',
        'selected' => $author,
        'show_option_none' => esc_html__('Select an author', 'post-mirror'),
        'option_none_value' => 0,
        'echo' => false,
    ]);
    ?>
    <p class="description"><?php echo esc_html__('Imported posts are saved as drafts and then left Pending Review under this author.', 'post-mirror'); ?></p>
    <?php
}

function pmir_render_category_field(): void
{
    pmir_render_taxonomy_field('category', 'pmir_category');
    ?>
    <p class="description"><?php echo esc_html__('Optional. Applied to every imported post.', 'post-mirror'); ?></p>
    <?php
}

function pmir_render_tag_field(): void
{
    pmir_render_taxonomy_field('post_tag', 'pmir_tag');
    ?>
    <p class="description"><?php echo esc_html__('Optional. Applied to every imported post.', 'post-mirror'); ?></p>
    <?php
}

function pmir_render_taxonomy_field(string $taxonomy, string $name): void
{
    if (!taxonomy_exists($taxonomy)) {
        return;
    }
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_dropdown_categories() builds escaped markup.
    wp_dropdown_categories([
        'taxonomy' => $taxonomy,
        'name' => $name,
        'id' => $name,
        'selected' => (int) get_option($name, 0),
        'show_option_none' => esc_html__('None', 'post-mirror'),
        'option_none_value' => '0',
        'hide_empty' => 0,
        'orderby' => 'name',
    ]);
}

function pmir_render_omit_trailing_people_field(): void
{
    $omit_trailing_people = (bool) get_option('pmir_omit_trailing_people', '1');
    ?>
    <input type="hidden" name="pmir_omit_trailing_people" value="1" />
    <label for="pmir_keep_trailing_people">
        <input type="checkbox" id="pmir_keep_trailing_people" name="pmir_omit_trailing_people" value="0"<?php checked(!$omit_trailing_people); ?> />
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

/** Create a new Make token when the page's form is posted. */
function pmir_handle_new_token(): void
{
    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_admin_referer() below verifies the nonce.
    if (!isset($_POST['action']) || sanitize_key(wp_unslash($_POST['action'])) !== 'pmir_new_token') {
        return;
    }
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to do that.', 'post-mirror'), '', ['response' => 403]);
    }
    check_admin_referer('pmir_new_token', 'pmir_new_token_nonce');
    $token = pmir_generate_token();
    nocache_headers();
    add_action('admin_notices', static function () use ($token): void {
        pmir_render_new_token_notice($token);
    });
}

/** Show a newly created Make token once. */
function pmir_render_new_token_notice(string $token): void
{
    ?>
    <div class="notice notice-success">
        <p><strong><?php echo esc_html__('New Make token', 'post-mirror'); ?></strong></p>
        <p><?php echo esc_html__('Copy this token now. It is shown once, only its hash is stored, and the old token no longer works.', 'post-mirror'); ?></p>
        <p><label for="pmir_new_token"><?php echo esc_html__('Token', 'post-mirror'); ?></label>
        <input type="text" id="pmir_new_token" name="pmir_new_token" readonly="readonly" class="large-text code" value="<?php echo esc_attr($token); ?>" /></p>
    </div>
    <?php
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
function pmir_admin_time(int|string $value): string
{
    $timestamp = is_numeric($value) ? (int) $value : strtotime((string) $value);
    $date = $timestamp > 0 ? wp_date('Y-m-d H:i:s', $timestamp) : '';
    return is_string($date) && $date !== '' ? $date : '—';
}

/** Print the Post Mirror page, its tabs and the open tab. */
function pmir_render_admin_page(): void
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to view this page.', 'post-mirror'), '', ['response' => 403]);
    }
    nocache_headers();
    pmir_require_list_tables();
    $tab = pmir_current_tab();
    $tabs = pmir_admin_tabs();
    ?>
    <div class="wrap">
        <h1><?php echo esc_html__('Post Mirror', 'post-mirror'); ?></h1>
        <nav class="nav-tab-wrapper" aria-label="<?php echo esc_attr__('Post Mirror sections', 'post-mirror'); ?>">
            <?php foreach ($tabs as $key => $label) : ?>
                <a href="<?php echo esc_url(pmir_admin_url($key)); ?>" class="nav-tab<?php echo $key === $tab ? ' nav-tab-active' : ''; ?>"<?php echo $key === $tab ? ' aria-current="page"' : ''; ?>><?php echo esc_html($label); ?></a>
            <?php endforeach; ?>
        </nav>
        <?php pmir_render_fetch_result(); ?>
        <?php
        if ($tab === 'not-imported') {
            pmir_render_not_imported_tab();
        } elseif ($tab === 'reconcile') {
            pmir_render_reconcile_tab();
        } else {
            pmir_render_settings_tab();
        }
    ?>
    </div>
    <?php
}

/** Settings and status tab content. */
function pmir_render_settings_tab(): void
{
    $status = pmir_status_summary();
    $scheme = wp_parse_url(get_option('home'), PHP_URL_SCHEME);
    $scheme = is_string($scheme) ? $scheme : null;
    $prepare_url = set_url_scheme(rest_url('post-mirror/v1/prepare'), $scheme);
    $images_url = set_url_scheme(rest_url('post-mirror/v1/images'), $scheme);
    $status_url = set_url_scheme(rest_url('post-mirror/v1/status'), $scheme);
    $token_set = (string) get_option('pmir_token_hash') !== '';
    $list_counts = pmir_list_view_counts();
    $seen_count = pmir_seen_post_count();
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
    <?php if (pmir_site_needs_https()) : ?>
        <div class="notice notice-warning">
            <p><strong><?php echo esc_html__('Post Mirror', 'post-mirror'); ?></strong></p>
            <p><?php echo esc_html(pmir_https_warning()); ?></p>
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
        <form method="post" action="<?php echo esc_url(pmir_admin_url()); ?>">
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

        <h2><?php esc_html_e('Fetch a post', 'post-mirror'); ?></h2>
        <?php pmir_render_fetch_form(); ?>

        <h2><?php echo esc_html__('Status', 'post-mirror'); ?></h2>
        <p>
            <?php echo esc_html(pmir_last_run_message($status['last_run'])); ?>
        </p>
        <p>
            <?php
    $last_asked = $status['last_asked'];
    echo $last_asked !== null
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
                <tr>
                    <td><?php echo esc_html__('Seen posts', 'post-mirror'); ?></td>
                    <td><?php echo esc_html((string) $seen_count); ?></td>
                </tr>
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
        <p><?php esc_html_e('Site Health checks the settings, the token, WP-Cron and the contact with Make.', 'post-mirror'); ?></p>
        <p>
            <a class="button" href="<?php echo esc_url(admin_url('site-health.php')); ?>"><?php esc_html_e('Open Site Health', 'post-mirror'); ?></a>
        </p>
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
    if (is_array($last_run) && (int) ($last_run['at'] ?? 0) > 0) {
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
