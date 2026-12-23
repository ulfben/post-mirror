<?php
/**
 * Settings, status, and administrative actions.
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The plugin owns its queue tables and reads fresh state for each worker step.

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

/**
 * Validate settings input. Returns [options to save, validation errors].
 * Nothing is saved when any field is invalid.
 */
function pmir_validate_settings($input)
{
    $errors = [];
    $organization = pmir_normalize_organization($input['pmir_organization'] ?? '');
    if ($organization === null) {
        $errors[] = 'Organisation must be a number or a full urn:li:organization:<number> URN.';
    }
    $author = absint($input['pmir_author'] ?? 0);
    if ($author <= 0 || !get_userdata($author)) {
        $errors[] = 'Choose an author who exists on this site.';
    }
    $category = absint($input['pmir_category'] ?? 0);
    if ($category > 0 && !term_exists($category, 'category')) {
        $errors[] = 'The chosen category does not exist.';
    }
    $tag = absint($input['pmir_tag'] ?? 0);
    if ($tag > 0 && !term_exists($tag, 'post_tag')) {
        $errors[] = 'The chosen tag does not exist.';
    }
    $keep_trailing_people = !empty($input['pmir_keep_trailing_people']);
    return [[
        'pmir_organization' => (string) $organization,
        'pmir_author' => $author,
        'pmir_category' => $category,
        'pmir_tag' => $tag,
        'pmir_omit_trailing_people' => $keep_trailing_people ? '0' : '1',
    ], $errors];
}

/** Save validated settings. Returns a list of validation errors, empty on success. */
function pmir_save_settings($input)
{
    [$options, $errors] = pmir_validate_settings($input);
    if ($errors) {
        return $errors;
    }
    foreach ($options as $name => $value) {
        update_option($name, $value);
    }
    return [];
}

/** Replace the Make token. Only its hash is stored; the new token is returned once. */
function pmir_generate_token()
{
    $token = wp_generate_password(48, false, false);
    update_option('pmir_token_hash', hash('sha256', $token), false);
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

/** Save the settings form. */
function pmir_handle_save_settings()
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html('You are not allowed to do that.'), '', ['response' => 403]);
    }
    check_admin_referer('pmir_save_settings', 'pmir_save_settings_nonce');
    $errors = pmir_save_settings(wp_unslash($_POST));
    if ($errors) {
        pmir_admin_redirect('settings_error', $errors);
    }
    pmir_admin_redirect('settings_saved');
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
    $urn = isset($_POST['urn']) ? sanitize_text_field(wp_unslash($_POST['urn'])) : '';
    check_admin_referer('pmir_retry_' . $urn, 'pmir_retry_nonce');
    if (!preg_match(PMIR_POST_URN, $urn) || !pmir_retry_job($urn)) {
        pmir_admin_redirect('retry_missing');
    }
    pmir_kick(true);
    pmir_admin_redirect('retried');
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
    $status = pmir_route_status();
    $health = $status['health'];
    $user = get_current_user_id();
    $errors = get_transient('pmir_admin_errors_' . $user);
    if (is_array($errors)) {
        delete_transient('pmir_admin_errors_' . $user);
    } else {
        $errors = [];
    }
    $new_token = is_string($new_token) ? $new_token : '';
    $reachability = get_transient('pmir_reachability_' . $user);
    $notice = isset($_GET['pmir_notice']) ? sanitize_key(wp_unslash($_GET['pmir_notice'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display notice; no action is taken.
    $organization = (string) get_option('pmir_organization', '');
    $author = (int) get_option('pmir_author', 0);
    $category = (int) get_option('pmir_category', 0);
    $tag = (int) get_option('pmir_tag', 0);
    $omit_trailing_people = (bool) get_option('pmir_omit_trailing_people', '1');
    $scheme = wp_parse_url(get_option('home'), PHP_URL_SCHEME);
    $prepare_url = set_url_scheme(rest_url('post-mirror/v1/prepare'), $scheme);
    $images_url = set_url_scheme(rest_url('post-mirror/v1/images'), $scheme);
    $status_url = set_url_scheme(rest_url('post-mirror/v1/status'), $scheme);
    $token_set = (string) get_option('pmir_token_hash') !== '';
    $users = get_users(['capability' => 'edit_posts', 'orderby' => 'display_name']);
    $categories = taxonomy_exists('category') ? get_terms(['taxonomy' => 'category', 'hide_empty' => false]) : [];
    $tags = taxonomy_exists('post_tag') ? get_terms(['taxonomy' => 'post_tag', 'hide_empty' => false]) : [];
    if (is_wp_error($categories)) {
        $categories = [];
    }
    if (is_wp_error($tags)) {
        $tags = [];
    }
    $counts = (array) $status['counts'];
    $state_labels = [
        'pending' => 'Pending',
        'imported' => 'Imported',
        'failed' => 'Failed',
        'blocked' => 'Blocked',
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
    $retryable = [];
    foreach ($status['problems'] as $problem) {
        if (in_array($problem->state, ['failed', 'blocked'], true)) {
            $retryable[] = $problem;
        }
    }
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

        <?php if ($errors) : ?>
            <div class="notice notice-error">
                <p><strong><?php echo esc_html('Settings were not saved'); ?></strong></p>
                <ul>
                    <?php foreach ($errors as $error) : ?>
                        <li><?php echo esc_html($error); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if ($notice === 'settings_saved') : ?>
            <div class="notice notice-success is-dismissible"><p><?php echo esc_html('Settings saved.'); ?></p></div>
        <?php elseif ($notice === 'retried') : ?>
            <div class="notice notice-success is-dismissible"><p><?php echo esc_html('The post was queued for retry.'); ?></p></div>
        <?php elseif ($notice === 'retry_missing') : ?>
            <div class="notice notice-error"><p><?php echo esc_html('That post is no longer failed or blocked.'); ?></p></div>
        <?php endif; ?>

        <?php if ($new_token !== '') : ?>
            <div class="notice notice-success">
                <p><strong><?php echo esc_html('New Make token'); ?></strong></p>
                <p><?php echo esc_html('Copy this token now. It is shown once, only its hash is stored, and the old token no longer works.'); ?></p>
                <p><label for="pmir_new_token"><?php echo esc_html('Token'); ?></label>
                <input type="text" id="pmir_new_token" name="pmir_new_token" readonly="readonly" class="large-text code" value="<?php echo esc_attr($new_token); ?>" /></p>
            </div>
        <?php endif; ?>

        <h2><?php echo esc_html('Settings'); ?></h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="pmir_save_settings" />
            <?php wp_nonce_field('pmir_save_settings', 'pmir_save_settings_nonce'); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="pmir_organization"><?php echo esc_html('Organisation'); ?></label></th>
                    <td>
                        <input type="text" id="pmir_organization" name="pmir_organization" class="regular-text"
                            value="<?php echo esc_attr($organization); ?>" />
                        <p class="description"><?php echo esc_html('The LinkedIn organisation number, or the full urn:li:organization:<number> URN.'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="pmir_author"><?php echo esc_html('Author'); ?></label></th>
                    <td>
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
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="pmir_category"><?php echo esc_html('Category'); ?></label></th>
                    <td>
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
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="pmir_tag"><?php echo esc_html('Tag'); ?></label></th>
                    <td>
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
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php echo esc_html('Trailing people'); ?></th>
                    <td>
                        <label for="pmir_keep_trailing_people">
                            <input type="checkbox" id="pmir_keep_trailing_people" name="pmir_keep_trailing_people" value="1"<?php
                            if (!$omit_trailing_people) {
                                echo ' checked="checked"';
                            }
    ?> />
                            <?php echo esc_html('Keep trailing paragraphs that only tag people'); ?>
                        </label>
                        <p class="description"><?php echo esc_html('When unchecked (the default), a trailing paragraph that only tags people is left out of imported posts.'); ?></p>
                    </td>
                </tr>
            </table>
            <p class="submit"><button type="submit" class="button button-primary"><?php echo esc_html('Save changes'); ?></button></p>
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

        <h2><?php echo esc_html('Posts that failed or are blocked'); ?></h2>
        <?php if (!$retryable) : ?>
            <p><?php echo esc_html('No failed or blocked posts.'); ?></p>
        <?php else : ?>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th><?php echo esc_html('Post'); ?></th>
                        <th><?php echo esc_html('State'); ?></th>
                        <th><?php echo esc_html('Attempts'); ?></th>
                        <th><?php echo esc_html('Reason'); ?></th>
                        <th><?php echo esc_html('Action'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($retryable as $problem) : ?>
                        <tr>
                            <td><code><?php echo esc_html((string) $problem->urn); ?></code></td>
                            <td><?php echo esc_html((string) $problem->state); ?></td>
                            <td><?php echo esc_html((string) (int) $problem->attempts); ?></td>
                            <td><?php echo esc_html((string) $problem->error); ?></td>
                            <td>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                                    <input type="hidden" name="action" value="pmir_retry" />
                                    <input type="hidden" name="urn" value="<?php echo esc_attr((string) $problem->urn); ?>" />
                                    <?php wp_nonce_field('pmir_retry_' . $problem->urn, 'pmir_retry_nonce'); ?>
                                    <button type="submit" class="button button-small"><?php echo esc_html('Retry'); ?></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <h2><?php echo esc_html('Skipped reshares'); ?></h2>
        <?php if (!$status['skipped_reshares']) : ?>
            <p><?php echo esc_html('No skipped reshares.'); ?></p>
        <?php else : ?>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th><?php echo esc_html('Post'); ?></th>
                        <th><?php echo esc_html('Reason'); ?></th>
                        <th><?php echo esc_html('First seen'); ?></th>
                        <th><?php echo esc_html('Last seen'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($status['skipped_reshares'] as $row) : ?>
                        <tr>
                            <td><a href="<?php echo esc_url('https://www.linkedin.com/feed/update/' . $row['urn'] . '/'); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html((string) $row['urn']); ?></a></td>
                            <td><?php echo esc_html((string) $row['reason']); ?></td>
                            <td><?php echo esc_html(pmir_admin_time((string) $row['first_seen'])); ?></td>
                            <td><?php echo esc_html(pmir_admin_time((string) $row['last_seen'])); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <h2><?php echo esc_html('Rejected posts'); ?></h2>
        <?php if (!$status['rejected']) : ?>
            <p><?php echo esc_html('No rejected posts.'); ?></p>
        <?php else : ?>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th><?php echo esc_html('Post'); ?></th>
                        <th><?php echo esc_html('Reason'); ?></th>
                        <th><?php echo esc_html('First seen'); ?></th>
                        <th><?php echo esc_html('Last seen'); ?></th>
                        <th><?php echo esc_html('Seen'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($status['rejected'] as $row) : ?>
                        <tr>
                            <td><code><?php echo esc_html((string) $row['urn']); ?></code></td>
                            <td><?php echo esc_html((string) $row['reason']); ?></td>
                            <td><?php echo esc_html(pmir_admin_time((string) $row['first_seen'])); ?></td>
                            <td><?php echo esc_html(pmir_admin_time((string) $row['last_seen'])); ?></td>
                            <td><?php echo esc_html((string) (int) $row['seen']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    <?php
}
