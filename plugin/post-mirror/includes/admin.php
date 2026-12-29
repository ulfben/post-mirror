<?php
/**
 * Settings, status, and administrative actions.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin owns its queue tables and reads fresh state for each worker step.

/** Load WordPress's list table and the plugin's subclasses when an admin page needs them. */
function pmir_require_list_tables()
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
function pmir_admin_menu()
{
    add_options_page('Post Mirror', 'Post Mirror', 'manage_options', 'post-mirror', 'pmir_render_settings_page');
}

/** The settings page address, optionally with query arguments. */
function pmir_admin_url($args = [])
{
    $url = admin_url('options-general.php?page=post-mirror');
    return $args ? add_query_arg($args, $url) : $url;
}

/** Redirect after a form post, keeping validation errors short-lived for this user. */
function pmir_admin_redirect($notice, $errors = [])
{
    $user = get_current_user_id();
    if ($errors) {
        set_transient('pmir_admin_errors_' . $user, array_values($errors), 60);
    }
    wp_safe_redirect(pmir_admin_url(['pmir_notice' => $notice]));
    exit;
}

/** Tell administrators in wp-admin when work is stuck. */
function pmir_admin_notice()
{
    if (!current_user_can('manage_options')) {
        return;
    }
    $health = pmir_health();
    if (!$health['messages']) {
        return;
    }
    $url = pmir_admin_url();
    echo '<div class="notice notice-error"><p><strong>' . esc_html('Post Mirror') . '</strong></p>';
    foreach ($health['messages'] as $message) {
        echo '<p>' . esc_html($message) . ' <a href="' . esc_url($url) . '">'
            . esc_html('Open Post Mirror settings') . '</a></p>';
    }
    echo '</div>';
}

/** Accept an organisation number or a full URN and return the canonical URN, or null. */
function pmir_normalize_organization($value)
{
    $value = trim((string) $value);
    if (!preg_match('/^(?:urn:li:organization:)?([0-9]+)$/i', $value, $matches)) {
        return null;
    }
    return 'urn:li:organization:' . $matches[1];
}

/** A message describing the settings still needed before importing, or an empty string. */
function pmir_setup_message()
{
    $missing = [];
    if (pmir_normalize_organization(get_option('pmir_organization')) === null) {
        $missing[] = 'the LinkedIn organisation';
    }
    $author = (int) get_option('pmir_author', 0);
    if ($author <= 0 || !get_userdata($author)) {
        $missing[] = 'an existing post author';
    }
    if (!$missing) {
        return '';
    }
    return 'Post Mirror is not set up: set ' . implode(' and ', $missing) . ' in Settings > Post Mirror before importing.';
}

/** Register the settings, section and fields with WordPress. */
function pmir_register_settings()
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
    add_settings_field('pmir_organization', esc_html('Organisation'), 'pmir_render_organization_field', 'post-mirror', 'pmir_settings', ['label_for' => 'pmir_organization']);
    add_settings_field('pmir_author', esc_html('Author'), 'pmir_render_author_field', 'post-mirror', 'pmir_settings', ['label_for' => 'pmir_author']);
    add_settings_field('pmir_category', esc_html('Category'), 'pmir_render_category_field', 'post-mirror', 'pmir_settings', ['label_for' => 'pmir_category']);
    add_settings_field('pmir_tag', esc_html('Tag'), 'pmir_render_tag_field', 'post-mirror', 'pmir_settings', ['label_for' => 'pmir_tag']);
    add_settings_field('pmir_omit_trailing_people', esc_html('Trailing people'), 'pmir_render_omit_trailing_people_field', 'post-mirror', 'pmir_settings');
}

function pmir_sanitize_organization($value)
{
    $organization = pmir_normalize_organization($value);
    if ($organization === null) {
        add_settings_error('post-mirror', 'pmir_organization', 'Organisation must be a number or a full urn:li:organization:<number> URN.');
        return (string) get_option('pmir_organization', '');
    }
    return $organization;
}

function pmir_sanitize_author($value)
{
    $author = absint($value);
    if ($author <= 0 || !get_userdata($author)) {
        add_settings_error('post-mirror', 'pmir_author', 'Choose an author who exists on this site.');
        return (int) get_option('pmir_author', 0);
    }
    return $author;
}

function pmir_sanitize_category($value)
{
    $category = absint($value);
    if ($category > 0 && !term_exists($category, 'category')) {
        add_settings_error('post-mirror', 'pmir_category', 'The chosen category does not exist.');
        return (int) get_option('pmir_category', 0);
    }
    return $category;
}

function pmir_sanitize_tag($value)
{
    $tag = absint($value);
    if ($tag > 0 && !term_exists($tag, 'post_tag')) {
        add_settings_error('post-mirror', 'pmir_tag', 'The chosen tag does not exist.');
        return (int) get_option('pmir_tag', 0);
    }
    return $tag;
}

function pmir_sanitize_omit_trailing_people($value)
{
    return (string) $value === '0' ? '0' : '1';
}

function pmir_render_organization_field()
{
    ?>
    <input type="text" id="pmir_organization" name="pmir_organization" class="regular-text"
        value="<?php echo esc_attr((string) get_option('pmir_organization', '')); ?>" />
    <p class="description"><?php echo esc_html('The LinkedIn organisation number, or the full urn:li:organization:<number> URN.'); ?></p>
    <?php
}

function pmir_render_author_field()
{
    $author = (int) get_option('pmir_author', 0);
    $users = get_users(['capability' => 'edit_posts', 'orderby' => 'display_name']);
    ?>
    <select id="pmir_author" name="pmir_author">
        <option value="0"><?php echo esc_html('Select an author'); ?></option>
        <?php foreach ($users as $user_row) : ?>
            <option value="<?php echo esc_attr((string) $user_row->ID); ?>"<?php
            if ($author === (int) $user_row->ID) {
                echo ' selected="selected"';
            }
            ?>><?php echo esc_html($user_row->display_name); ?></option>
        <?php endforeach; ?>
    </select>
    <p class="description"><?php echo esc_html('Imported posts are saved as drafts and then left Pending Review under this author.'); ?></p>
    <?php
}

function pmir_render_category_field()
{
    $category = (int) get_option('pmir_category', 0);
    $categories = taxonomy_exists('category') ? get_terms(['taxonomy' => 'category', 'hide_empty' => false]) : [];
    if (is_wp_error($categories)) {
        $categories = [];
    }
    ?>
    <select id="pmir_category" name="pmir_category">
        <option value="0"><?php echo esc_html('None'); ?></option>
        <?php foreach ($categories as $term) : ?>
            <option value="<?php echo esc_attr((string) $term->term_id); ?>"<?php
            if ($category === (int) $term->term_id) {
                echo ' selected="selected"';
            }
            ?>><?php echo esc_html($term->name); ?></option>
        <?php endforeach; ?>
    </select>
    <p class="description"><?php echo esc_html('Optional. Applied to every imported post.'); ?></p>
    <?php
}

function pmir_render_tag_field()
{
    $tag = (int) get_option('pmir_tag', 0);
    $tags = taxonomy_exists('post_tag') ? get_terms(['taxonomy' => 'post_tag', 'hide_empty' => false]) : [];
    if (is_wp_error($tags)) {
        $tags = [];
    }
    ?>
    <select id="pmir_tag" name="pmir_tag">
        <option value="0"><?php echo esc_html('None'); ?></option>
        <?php foreach ($tags as $term) : ?>
            <option value="<?php echo esc_attr((string) $term->term_id); ?>"<?php
            if ($tag === (int) $term->term_id) {
                echo ' selected="selected"';
            }
            ?>><?php echo esc_html($term->name); ?></option>
        <?php endforeach; ?>
    </select>
    <p class="description"><?php echo esc_html('Optional. Applied to every imported post.'); ?></p>
    <?php
}

function pmir_render_omit_trailing_people_field()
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
        <?php echo esc_html('Keep trailing paragraphs that only tag people'); ?>
    </label>
    <p class="description"><?php echo esc_html('When unchecked (the default), a trailing paragraph that only tags people is left out of imported posts.'); ?></p>
    <?php
}

/** Replace the Make token. Only its hash is stored; the new token is returned once. */
function pmir_generate_token()
{
    $token = wp_generate_password(48, false, false);
    update_option('pmir_token_hash', wp_fast_hash($token), false);
    return $token;
}

/** Check whether the site can call its own status endpoint, without a token or worker. */
function pmir_check_reachability()
{
    $scheme = wp_parse_url(get_option('home'), PHP_URL_SCHEME);
    $response = wp_remote_get(set_url_scheme(rest_url('post-mirror/v1/status'), $scheme), [
        'timeout' => 3,
        'redirection' => 0,
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter.
        'sslverify' => apply_filters('https_local_ssl_verify', false),
        'headers' => ['User-Agent' => 'Post Mirror self-check'],
    ]);
    $checked_at = time();
    if (is_wp_error($response)) {
        return [
            'ok' => false,
            'code' => null,
            'message' => 'Not reachable: the site could not call its own status address ('
                . $response->get_error_message() . '). Check the site address and that the site can reach itself.',
            'checked_at' => $checked_at,
        ];
    }
    $code = (int) wp_remote_retrieve_response_code($response);
    if ($code === 200 || $code === 401) {
        return [
            'ok' => true,
            'code' => $code,
            'message' => 'Reachable: the site answered its own status address (HTTP ' . $code . ').'
                . ($code === 401 ? ' A 401 is expected because this check sends no token.' : ''),
            'checked_at' => $checked_at,
        ];
    }
    return [
        'ok' => false,
        'code' => $code,
        'message' => 'Not reachable: the status address answered HTTP ' . $code
            . ' instead of 200 or 401. Check the site address, redirects and security plugins.',
        'checked_at' => $checked_at,
    ];
}

/** Reset one failed or blocked job so the worker tries it again. */
function pmir_retry_job($urn)
{
    global $wpdb;
    $jobs = pmir_table('jobs');
    $state = $wpdb->get_var($wpdb->prepare(
        "SELECT state FROM {$wpdb->prefix}pmir_jobs WHERE urn = %s",
        $urn,
    ));
    if (!in_array($state, ['failed', 'blocked'], true)) {
        return false;
    }
    $updated = $wpdb->update($jobs, [
        'state' => 'pending',
        'attempts' => 0,
        'error' => null,
        'retry_at' => 0,
    ], ['urn' => $urn]);
    if ($updated === false) {
        return false;
    }
    $wpdb->query($wpdb->prepare(
        "UPDATE {$wpdb->prefix}pmir_images SET unavailable = 0 WHERE post_urn = %s",
        $urn,
    ));
    return true;
}

/** Create a new Make token. */
function pmir_handle_new_token()
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html('You are not allowed to do that.'), '', ['response' => 403]);
    }
    check_admin_referer('pmir_new_token', 'pmir_new_token_nonce');
    $token = pmir_generate_token();
    nocache_headers();
    pmir_render_settings_page($token);
    exit;
}

/** Run the self-reachability check and keep the result briefly for this user. */
function pmir_handle_check_reachability()
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html('You are not allowed to do that.'), '', ['response' => 403]);
    }
    check_admin_referer('pmir_check_reachability', 'pmir_check_reachability_nonce');
    set_transient('pmir_reachability_' . get_current_user_id(), pmir_check_reachability(), 5 * 60);
    pmir_admin_redirect('reachability');
}

/** Retry one failed or blocked post and start a worker. */
function pmir_handle_retry()
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html('You are not allowed to do that.'), '', ['response' => 403]);
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- check_admin_referer() below verifies the _wpnonce query argument.
    $urn = isset($_REQUEST['urn']) ? sanitize_text_field(wp_unslash($_REQUEST['urn'])) : '';
    check_admin_referer('pmir_retry_' . $urn);
    if (!preg_match(PMIR_POST_URN, $urn) || !pmir_retry_job($urn)) {
        pmir_set_fetch_result('error', [__('That post is no longer failed or blocked.', 'post-mirror')]);
        pmir_redirect_back();
    }
    pmir_schedule_work();
    pmir_run_inline_work();
    pmir_set_fetch_result('success', [__('The post was queued for retry.', 'post-mirror')]);
    pmir_redirect_back();
}

/** Local date and time for an ISO string or Unix timestamp. */
function pmir_admin_time($value)
{
    $timestamp = is_numeric($value) ? (int) $value : strtotime((string) $value);
    return $timestamp > 0 ? wp_date('Y-m-d H:i:s', $timestamp) : '—';
}

/** Print the settings and status page. */
function pmir_render_settings_page($new_token = '')
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html('You are not allowed to view this page.'), '', ['response' => 403]);
    }
    nocache_headers();
    pmir_require_list_tables();
    $status = pmir_route_status();
    $health = $status['health'];
    $user = get_current_user_id();
    $new_token = is_string($new_token) ? $new_token : '';
    $reachability = get_transient('pmir_reachability_' . $user);
    $scheme = wp_parse_url(get_option('home'), PHP_URL_SCHEME);
    $prepare_url = set_url_scheme(rest_url('post-mirror/v1/prepare'), $scheme);
    $images_url = set_url_scheme(rest_url('post-mirror/v1/images'), $scheme);
    $status_url = set_url_scheme(rest_url('post-mirror/v1/status'), $scheme);
    $token_set = (string) get_option('pmir_token_hash') !== '';
    $counts = (array) $status['counts'];
    $list_counts = pmir_list_view_counts();
    $state_labels = [
        'pending' => 'Pending',
        'imported' => 'Imported',
        'failed' => 'Failed',
        'blocked' => 'Blocked',
        'skipped' => 'Skipped',
        'rejected' => 'Rejected',
    ];
    $rows = [];
    foreach ($state_labels as $state => $label) {
        $rows[$state] = (int) ($counts[$state] ?? 0);
    }
    foreach ($counts as $state => $count) {
        if (!isset($rows[$state])) {
            $rows[$state] = (int) $count;
        }
    }
    $rows['skipped'] = (int) $list_counts['skipped'];
    $rows['rejected'] = (int) $list_counts['rejected'];
    ?>
    <div class="wrap">
        <h1><?php echo esc_html('Post Mirror'); ?></h1>

        <?php if ($health['messages']) : ?>
            <div class="notice notice-error">
                <p><strong><?php echo esc_html('Post Mirror needs attention'); ?></strong></p>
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
                <p><strong><?php echo esc_html('New Make token'); ?></strong></p>
                <p><?php echo esc_html('Copy this token now. It is shown once, only its hash is stored, and the old token no longer works.'); ?></p>
                <p><label for="pmir_new_token"><?php echo esc_html('Token'); ?></label>
                <input type="text" id="pmir_new_token" name="pmir_new_token" readonly="readonly" class="large-text code" value="<?php echo esc_attr($new_token); ?>" /></p>
            </div>
        <?php endif; ?>

        <h2><?php echo esc_html('Settings'); ?></h2>
        <form method="post" action="options.php">
            <?php settings_fields('post-mirror'); ?>
            <?php do_settings_sections('post-mirror'); ?>
            <?php submit_button(); ?>
        </form>

        <h2><?php echo esc_html('Make token'); ?></h2>
        <p><?php echo $token_set
            ? esc_html('A Make token is set.')
            : esc_html('No Make token is set yet. Create one and paste it into Make.'); ?></p>
        <p><?php echo esc_html('Creating a new token immediately stops the old token from working. The new token is shown once.'); ?></p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="pmir_new_token" />
            <?php wp_nonce_field('pmir_new_token', 'pmir_new_token_nonce'); ?>
            <button type="submit" class="button"><?php echo esc_html('Create a new token'); ?></button>
        </form>

        <h2><?php echo esc_html('Addresses for Make'); ?></h2>
        <p><?php echo esc_html('Paste these two addresses into Make. The status address is for checking the connection.'); ?></p>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><label for="pmir_prepare_url"><?php echo esc_html('Prepare'); ?></label></th>
                <td><input type="text" readonly="readonly" id="pmir_prepare_url" class="large-text code" value="<?php echo esc_attr($prepare_url); ?>" /></td>
            </tr>
            <tr>
                <th scope="row"><label for="pmir_images_url"><?php echo esc_html('Images'); ?></label></th>
                <td><input type="text" readonly="readonly" id="pmir_images_url" class="large-text code" value="<?php echo esc_attr($images_url); ?>" /></td>
            </tr>
            <tr>
                <th scope="row"><label for="pmir_status_url"><?php echo esc_html('Status'); ?></label></th>
                <td><input type="text" readonly="readonly" id="pmir_status_url" class="large-text code" value="<?php echo esc_attr($status_url); ?>" /></td>
            </tr>
        </table>

        <h2><?php echo esc_html('Commands'); ?></h2>
        <p>
            <a class="button" href="<?php echo esc_url(pmir_admin_page_url('post-mirror-reconcile')); ?>"><?php esc_html_e('Reconcile with WordPress', 'post-mirror'); ?></a>
            <a class="button" href="<?php echo esc_url(pmir_admin_page_url('post-mirror-report')); ?>"><?php esc_html_e('Report', 'post-mirror'); ?></a>
            <a class="button" href="<?php echo esc_url(admin_url('site-health.php')); ?>"><?php esc_html_e('Site Health', 'post-mirror'); ?></a>
        </p>
        <p><?php esc_html_e('Reconcile lists posts that are missing from WordPress, in the trash, reassigned to another source, or unknown to the queue. Report counts every post seen and groups the reasons for skipped and rejected posts.', 'post-mirror'); ?></p>
        <h3><?php esc_html_e('Fetch a post', 'post-mirror'); ?></h3>
        <?php pmir_render_fetch_form(); ?>

        <h2><?php echo esc_html('Self-reachability'); ?></h2>
        <p><?php echo esc_html('The plugin starts work by calling its own status address. If the site cannot reach itself, the next request from Make does the work instead.'); ?></p>
        <?php if (is_array($reachability) && isset($reachability['message'])) : ?>
            <?php if (!empty($reachability['ok'])) : ?>
                <div class="notice notice-success inline"><p><?php echo esc_html($reachability['message']); ?></p></div>
            <?php else : ?>
                <div class="notice notice-error inline"><p><?php echo esc_html($reachability['message']); ?></p></div>
            <?php endif; ?>
            <p class="description"><?php echo esc_html('Checked ' . pmir_admin_time((int) ($reachability['checked_at'] ?? 0)) . '.'); ?></p>
        <?php else : ?>
            <p><?php echo esc_html('Not checked yet.'); ?></p>
        <?php endif; ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="pmir_check_reachability" />
            <?php wp_nonce_field('pmir_check_reachability', 'pmir_check_reachability_nonce'); ?>
            <button type="submit" class="button"><?php echo esc_html('Check the site can reach itself'); ?></button>
        </form>

        <h2><?php echo esc_html('Status'); ?></h2>
        <p>
            <?php
            $last_run = $status['last_run'];
    if (is_array($last_run) && !empty($last_run['at'])) {
        echo esc_html('Last worker run: ' . pmir_admin_time((int) $last_run['at'])
            . ' (' . (int) ($last_run['steps'] ?? 0) . ' steps, '
            . (float) ($last_run['seconds'] ?? 0) . 's).');
    } else {
        echo esc_html('Last worker run: never.');
    }
    ?>
        </p>
        <p>
            <?php
    $last_asked = $status['last_asked'];
    echo $last_asked
        ? esc_html('Work last asked for: ' . pmir_admin_time((string) $last_asked) . '.')
        : esc_html('Work has not been asked for yet.');
    ?>
        </p>
        <table class="widefat striped" style="max-width: 30em">
            <thead><tr><th><?php echo esc_html('Queue'); ?></th><th><?php echo esc_html('Count'); ?></th></tr></thead>
            <tbody>
                <?php foreach ($rows as $state => $count) : ?>
                    <tr>
                        <td><?php echo esc_html($state_labels[$state] ?? (string) $state); ?></td>
                        <td><?php echo esc_html((string) $count); ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr>
                    <td><?php echo esc_html('Images waiting'); ?></td>
                    <td><?php echo esc_html((string) (int) $status['images_waiting']); ?></td>
                </tr>
            </tbody>
        </table>
        <p>
            <a class="button" href="<?php echo esc_url(pmir_admin_page_url('post-mirror-lists')); ?>"><?php esc_html_e('Open the failed, skipped and rejected lists', 'post-mirror'); ?></a>
        </p>
    </div>
    <?php
}
