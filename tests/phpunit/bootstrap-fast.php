<?php

/**
 * Bootstrap the fast PHPUnit suite from the plugin files and the WordPress
 * functions they call, without a database.
 */

ini_set('memory_limit', '512M');

$repository = dirname(__DIR__, 2);
$configured = getenv('PMIR_WORDPRESS_DIR');
if (is_string($configured) && $configured !== '') {
    $wordpress = rtrim($configured, '/\\');
    if (!is_file($wordpress . '/wp-includes/version.php')) {
        fwrite(STDERR, "PMIR_WORDPRESS_DIR does not contain WordPress ($wordpress).\n");
        exit(1);
    }
} else {
    $wordpress = $repository . '/.wp-cache/wordpress';
    if (!is_file($wordpress . '/wp-includes/version.php')) {
        fwrite(STDERR, "WordPress is not installed in .wp-cache/wordpress. Run scripts/install_wordpress.sh first, or set PMIR_WORDPRESS_DIR.\n");
        exit(1);
    }
}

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
