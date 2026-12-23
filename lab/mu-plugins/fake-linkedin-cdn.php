<?php
// Test only: https://fake.licdn.com/... is answered with a photo from uploads/fixtures.
add_filter('pre_http_request', function ($pre, $args, $url) {
    if (strpos($url, 'https://fake.licdn.com/') === 0) {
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
    return $pre;
}, 10, 3);
