<?php
// Test only: synthetic HTTP and DNS answers for the lab.
function pmir_test_fire_curl_hook($args, $url) {
    $handle = curl_init();
    if ($handle === false) {
        return;
    }
    do_action_ref_array('http_api_curl', [&$handle, $args, $url]);
    curl_close($handle);
}

add_filter('pmir_resolve_host', function ($filtered, $host) {
    $hosts = get_option('pmir_test_hosts');
    if (is_array($hosts) && array_key_exists($host, $hosts)) {
        return $hosts[$host];
    }
    return $filtered;
}, 10, 2);

add_filter('pre_http_request', function ($pre, $args, $url) {
    if (get_option('pmir_test_log_http') || is_array(get_option('pmir_test_http'))) {
        $log = get_option('pmir_test_http_log', []);
        if (!is_array($log)) {
            $log = [];
        }
        if (get_option('pmir_test_log_http') || array_key_exists($url, (array) get_option('pmir_test_http', []))) {
            $log[] = $url;
            update_option('pmir_test_http_log', $log, false);
        }
    }
    $stubs = get_option('pmir_test_http');
    if (is_array($stubs) && array_key_exists($url, $stubs)) {
        $stub = $stubs[$url];
        if (isset($stub['error'])) {
            return new WP_Error('pmir_test', $stub['error']);
        }
        pmir_test_fire_curl_hook($args, $url);
        $body = (string) ($stub['body'] ?? '');
        $limit = $args['limit_response_size'] ?? null;
        if (is_int($limit)) {
            $body = substr($body, 0, $limit);
        }
        return [
            'headers' => $stub['headers'] ?? [],
            'body' => $body,
            'response' => ['code' => (int) ($stub['code'] ?? 200), 'message' => 'Stub'],
            'cookies' => [],
            'filename' => null,
        ];
    }
    if (strpos($url, 'https://fake.licdn.com/') === 0) {
        pmir_test_fire_curl_hook($args, $url);
        sleep(1);
        if (strpos($url, 'gone') !== false) {
            return ['headers' => [], 'body' => '', 'response' => ['code' => 403, 'message' => 'Forbidden'], 'cookies' => [], 'filename' => null];
        }
        copy(WP_CONTENT_DIR . '/uploads/fixtures/' . (strpos($url, 'huge') !== false ? 'huge.jpg' : 'photo.jpg'), $args['filename']);
        return ['headers' => [], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => $args['filename']];
    }
    // Switch on with: wp option update pmir_test_no_loopback 1
    if (strpos($url, '/post-mirror/v1/work') !== false && get_option('pmir_test_no_loopback')) {
        return new WP_Error('blocked', 'Loopback blocked for the test');
    }
    // Switch on with: wp option update pmir_test_no_cron 1
    if (strpos($url, 'wp-cron.php') !== false && get_option('pmir_test_no_cron')) {
        return new WP_Error('blocked', 'WP-Cron blocked for the test');
    }
    return $pre;
}, 10, 3);
