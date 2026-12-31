<?php

/**
 * Bootstrap the fast PHPUnit suite from the plugin files and the WordPress
 * functions they call, without a database.
 */

ini_set('memory_limit', '512M');

function pmir_phpunit_remove_tree(string $path): void
{
    if (!is_dir($path)) {
        if (is_file($path)) {
            unlink($path);
        }
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($items as $item) {
        if ($item->isDir()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($path);
}

function pmir_phpunit_download(string $url, string $path): void
{
    if (function_exists('curl_init')) {
        $file = fopen($path, 'wb');
        if ($file === false) {
            throw new RuntimeException('Could not write WordPress archive to ' . $path);
        }
        $handle = curl_init($url);
        curl_setopt($handle, CURLOPT_FILE, $file);
        curl_setopt($handle, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($handle, CURLOPT_MAXREDIRS, 5);
        curl_setopt($handle, CURLOPT_FAILONERROR, true);
        curl_setopt($handle, CURLOPT_TIMEOUT, 120);
        $success = curl_exec($handle);
        $error = curl_error($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        fclose($file);
        if ($success === false || $status >= 400) {
            @unlink($path);
            throw new RuntimeException('Could not download WordPress from ' . $url . ': ' . $error);
        }
        return;
    }
    $contents = @file_get_contents($url);
    if ($contents === false) {
        throw new RuntimeException('Could not download WordPress from ' . $url);
    }
    file_put_contents($path, $contents);
}

function pmir_phpunit_install_wordpress(string $cache): void
{
    if (!is_dir($cache) && !mkdir($cache, 0777, true) && !is_dir($cache)) {
        throw new RuntimeException('Could not create WordPress cache directory: ' . $cache);
    }
    $url = (string) (getenv('PMIR_WORDPRESS_URL') ?: 'https://wordpress.org/latest.tar.gz');
    $archive = $cache . '/latest.tar.gz';
    $staging = $cache . '/extract-' . getmypid();
    pmir_phpunit_download($url, $archive);
    pmir_phpunit_remove_tree($staging);
    mkdir($staging, 0777, true);
    try {
        $phar = new PharData($archive);
        $phar->extractTo($staging, null, true);
    } catch (Throwable $exception) {
        pmir_phpunit_remove_tree($staging);
        @unlink($archive);
        throw new RuntimeException('Could not extract WordPress from ' . $url . ': ' . $exception->getMessage());
    }
    $root = $staging . '/wordpress';
    if (!is_file($root . '/wp-includes/version.php')) {
        pmir_phpunit_remove_tree($staging);
        @unlink($archive);
        throw new RuntimeException('The WordPress archive from ' . $url . ' did not contain wordpress/wp-includes/version.php');
    }
    $target = $cache . '/wordpress';
    pmir_phpunit_remove_tree($target);
    rename($root, $target);
    pmir_phpunit_remove_tree($staging);
    @unlink($archive);
}

if (PHP_SAPI === 'cli' && ($_SERVER['argv'][1] ?? '') === '--pmir-install-wordpress') {
    pmir_phpunit_install_wordpress((string) ($_SERVER['argv'][2] ?? ''));
    exit(0);
}

function pmir_phpunit_install_wordpress_separately(string $cache): void
{
    if (!function_exists('proc_open')) {
        pmir_phpunit_install_wordpress($cache);
        return;
    }
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, __FILE__, '--pmir-install-wordpress', $cache],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    if (!is_resource($process)) {
        pmir_phpunit_install_wordpress($cache);
        return;
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    if ($status !== 0) {
        throw new RuntimeException('Could not install WordPress: ' . trim((string) $stderr . ' ' . (string) $stdout));
    }
}

function pmir_phpunit_wordpress_dir(): string
{
    $configured = getenv('PMIR_WORDPRESS_DIR');
    if (is_string($configured) && $configured !== '' && is_file(rtrim($configured, '/\\') . '/wp-includes/version.php')) {
        return rtrim($configured, '/\\');
    }
    $cache = dirname(__DIR__, 2) . '/.wp-cache';
    $root = $cache . '/wordpress';
    if (!is_file($root . '/wp-includes/version.php')) {
        pmir_phpunit_install_wordpress_separately($cache);
    }
    return $root;
}

$wordpress = pmir_phpunit_wordpress_dir();
$repository = dirname(__DIR__, 2);

define('ABSPATH', $wordpress . '/');
define('WPINC', 'wp-includes');
define('WP_DEBUG', false);
if (!defined('REQUESTS_SILENCE_PSR0_DEPRECATIONS')) {
    define('REQUESTS_SILENCE_PSR0_DEPRECATIONS', true);
}

require_once ABSPATH . WPINC . '/load.php';
require_once ABSPATH . WPINC . '/default-constants.php';
wp_initial_constants();
require_once ABSPATH . WPINC . '/version.php';

$required = [
    'plugin.php',
    'class-wp-error.php',
    'l10n.php',
    'class-wp-textdomain-registry.php',
    'formatting.php',
    'functions.php',
    'kses.php',
    'http.php',
    'class-wp-http.php',
    'blocks.php',
    'class-wp-token-map.php',
    'html-api/html5-named-character-references.php',
    'html-api/class-wp-html-decoder.php',
    'html-api/class-wp-html-tag-processor.php',
    'general-template.php',
    'link-template.php',
    'cache.php',
    'pomo/mo.php',
];
$optional = [
    'class-requests.php',
    'class-wp-http-response.php',
    'class-wp-http-requests-response.php',
    'class-wp-http-requests-hooks.php',
    'class-wp-block-parser-block.php',
    'class-wp-block-parser-frame.php',
    'class-wp-block-parser.php',
    'class-wp-block-processor.php',
    'class-wp-block-type-registry.php',
    'html-api/class-wp-html-attribute-token.php',
    'html-api/class-wp-html-span.php',
    'html-api/class-wp-html-text-replacement.php',
    'html-api/class-wp-html-doctype-info.php',
    'html-api/class-wp-html-open-elements.php',
    'html-api/class-wp-html-active-formatting-elements.php',
    'html-api/class-wp-html-stack-event.php',
    'html-api/class-wp-html-processor-state.php',
    'html-api/class-wp-html-unsupported-exception.php',
    'html-api/class-wp-html-token.php',
    'html-api/class-wp-html-processor.php',
    'rest-api/class-wp-rest-request.php',
    'rest-api/class-wp-rest-response.php',
];
foreach (array_merge($required, $optional) as $file) {
    if ($file === 'class-wp-http-requests-response.php' || $file === 'class-wp-http-requests-hooks.php') {
        require_once ABSPATH . WPINC . '/class-requests.php';
    }
    $path = ABSPATH . WPINC . '/' . $file;
    if (is_file($path)) {
        require_once $path;
    }
}

if (!defined('WP_LANG_DIR')) {
    define('WP_LANG_DIR', WP_CONTENT_DIR . '/languages');
}
define('WP_PLUGIN_DIR', $repository . '/plugin');
define('WP_PLUGIN_URL', 'http://example.org/wp-content/plugins');
define('WPMU_PLUGIN_DIR', WP_CONTENT_DIR . '/mu-plugins');
define('WPMU_PLUGIN_URL', 'http://example.org/wp-content/mu-plugins');

add_filter('pre_option_home', static function (): string {
    return 'http://example.org';
});
add_filter('pre_option_siteurl', static function (): string {
    return 'http://example.org';
});
add_filter('pre_option_WPLANG', static function (): string {
    return '';
});
wp_plugin_directory_constants();
$GLOBALS['wp_textdomain_registry'] = new WP_Textdomain_Registry();
$GLOBALS['wp_textdomain_registry']->init();
wp_cache_init();
$GLOBALS['wp_plugin_paths'] = [];

require_once $repository . '/plugin/post-mirror/post-mirror.php';
