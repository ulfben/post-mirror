<?php

/**
 * Run one worker round, optionally killing its database connection during the
 * image download and holding it there until the test releases it.
 * Env: PMIR_LOCK_MODE (plain|kill|hold), PMIR_LOCK_TAG, PMIR_LOCK_URL.
 */

global $wpdb;
$mode = (string) getenv('PMIR_LOCK_MODE');
$tag = (string) getenv('PMIR_LOCK_TAG');
$url = (string) getenv('PMIR_LOCK_URL');
$uploads = wp_upload_dir();
$ready = trailingslashit($uploads['basedir']) . 'pmir-lock-' . $tag . '-ready';
$release = trailingslashit($uploads['basedir']) . 'pmir-lock-' . $tag . '-release';

if ($mode === 'kill' || $mode === 'hold') {
    add_filter('pre_http_request', function ($pre, $args, $request_url) use ($wpdb, $mode, $url, $ready, $release) {
        if ($request_url !== $url) {
            return $pre;
        }
        if ($mode === 'kill') {
            $other = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
            if ($other->connect_error) {
                fwrite(STDERR, "could not connect to kill: {$other->connect_error}\n");
                exit(3);
            }
            $other->query('KILL ' . (int) mysqli_thread_id($wpdb->dbh));
            $other->close();
        }
        file_put_contents($ready, '1');
        $deadline = microtime(true) + 30;
        while (!file_exists($release) && microtime(true) < $deadline) {
            usleep(10000);
        }
        if (!file_exists($release)) {
            fwrite(STDERR, "lock test was never released\n");
            exit(4);
        }
        copy(WP_CONTENT_DIR . '/uploads/fixtures/photo.jpg', $args['filename']);
        return [
            'headers' => [],
            'body' => '',
            'response' => ['code' => 200, 'message' => 'Stub'],
            'cookies' => [],
            'filename' => $args['filename'],
        ];
    }, 0, 3);
}

pmir_work();
echo json_encode(['last_run' => get_option('pmir_last_run', null)]), "\n";
