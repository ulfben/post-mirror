<?php

/**
 * Bootstrap the database-backed PHPUnit suite inside the lab's WordPress.
 */

ini_set('memory_limit', '512M');

$root = getenv('PMIR_WP_ROOT');
if (!is_string($root) || $root === '') {
    $root = '/var/www/html';
}
$root = rtrim($root, '/');
$load = $root . '/wp-load.php';
if (!is_file($load)) {
    throw new RuntimeException('WordPress not found at ' . $load . '; run this suite inside the lab.');
}

require_once $load;

if (!function_exists('pmir_parse_post')) {
    $plugin = $root . '/wp-content/plugins/post-mirror/post-mirror.php';
    if (!is_file($plugin)) {
        throw new RuntimeException('Post Mirror not found at ' . $plugin);
    }
    require_once $plugin;
}

require_once __DIR__ . '/Lab/LabTestCase.php';
