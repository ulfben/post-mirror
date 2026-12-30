<?php

// Test only: synthetic HTTP and DNS answers for the lab.
function pmir_test_ip_public($ip)
{
    return (bool) filter_var((string) $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
}

function pmir_test_redirect_allowed($url)
{
    if (!function_exists('pmir_valid_fetch_url') || !pmir_valid_fetch_url($url)) {
        return false;
    }
    $parts = wp_parse_url($url);
    $host = strtolower((string) ($parts['host'] ?? ''));
    if ($host === '') {
        return false;
    }
    $hosts = get_option('pmir_test_hosts');
    if (is_array($hosts) && array_key_exists($host, $hosts)) {
        $addresses = (array) $hosts[$host];
        if (!$addresses) {
            return false;
        }
        foreach ($addresses as $ip) {
            if (!pmir_test_ip_public($ip)) {
                return false;
            }
        }
        return true;
    }
    $literal = trim($host, '[]');
    if (filter_var($literal, FILTER_VALIDATE_IP)) {
        return pmir_test_ip_public($literal);
    }
    return true;
}

function pmir_test_log_url($url)
{
    $stubs = get_option('pmir_test_http');
    if (get_option('pmir_test_log_http') || (is_array($stubs) && array_key_exists($url, $stubs))) {
        $log = get_option('pmir_test_http_log', []);
        if (!is_array($log)) {
            $log = [];
        }
        $log[] = $url;
        update_option('pmir_test_http_log', $log, false);
    }
}

add_filter('pre_http_request', function ($pre, $args, $url) {
    pmir_test_log_url($url);
    $stubs = get_option('pmir_test_http');
    if (is_array($stubs) && array_key_exists($url, $stubs)) {
        $current = $url;
        $redirections = (int) ($args['redirection'] ?? 0);
        $limit = $args['limit_response_size'] ?? null;
        while (true) {
            if (!array_key_exists($current, $stubs)) {
                return new WP_Error('pmir_test', 'no stub for ' . $current);
            }
            $stub = $stubs[$current];
            if (isset($stub['error'])) {
                return new WP_Error('pmir_test', $stub['error']);
            }
            $code = (int) ($stub['code'] ?? 200);
            $headers = is_array($stub['headers'] ?? null) ? $stub['headers'] : [];
            $location = '';
            foreach ($headers as $name => $value) {
                if (strtolower((string) $name) === 'location') {
                    $location = is_array($value) ? (string) end($value) : (string) $value;
                    break;
                }
            }
            if ($code >= 300 && $code < 400 && $location !== '' && $redirections > 0) {
                $next = WP_Http::make_absolute_url($location, $current);
                if (!pmir_test_redirect_allowed($next)) {
                    return new WP_Error('http_request_failed', 'A valid URL was not provided.');
                }
                $redirections--;
                $current = $next;
                pmir_test_log_url($current);
                continue;
            }
            $body = (string) ($stub['body'] ?? '');
            if (is_int($limit)) {
                $body = substr($body, 0, $limit);
            }
            $response = [
                'headers' => $headers,
                'body' => $body,
                'response' => ['code' => $code, 'message' => 'Stub'],
                'cookies' => [],
                'filename' => null,
            ];
            if (class_exists('WP_HTTP_Requests_Response') && class_exists('WpOrg\Requests\Response')) {
                $object = new WpOrg\Requests\Response();
                $object->url = $current;
                $object->status_code = $code;
                $response['http_response'] = new WP_HTTP_Requests_Response($object);
            }
            return $response;
        }
    }
    if (strpos($url, 'https://fake.licdn.com/') === 0) {
        sleep(1);
        if (strpos($url, 'gone') !== false) {
            return ['headers' => [], 'body' => '', 'response' => ['code' => 403, 'message' => 'Forbidden'], 'cookies' => [], 'filename' => null];
        }
        copy(WP_CONTENT_DIR . '/uploads/fixtures/' . (strpos($url, 'huge') !== false ? 'huge.jpg' : 'photo.jpg'), $args['filename']);
        return ['headers' => [], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => $args['filename']];
    }
    // Switch on with: wp option update pmir_test_no_loopback 1
    if (strpos($url, 'wp-cron.php') !== false && get_option('pmir_test_no_loopback')) {
        return new WP_Error('blocked', 'Loopback blocked for the test');
    }
    // Switch on with: wp option update pmir_test_no_cron 1
    if (strpos($url, 'wp-cron.php') !== false && get_option('pmir_test_no_cron')) {
        return new WP_Error('blocked', 'WP-Cron blocked for the test');
    }
    return $pre;
}, 10, 3);

// Stands in for another plugin's slow WP-Cron job.
add_action('pmir_test_slow_job', function () {
    sleep(12);
});

add_action('rest_api_init', function () {
    register_rest_route('pmir-test/v1', '/config', [
        'methods' => 'GET',
        'permission_callback' => '__return_true',
        'callback' => function () {
            return rest_ensure_response([
                'disable_wp_cron' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
            ]);
        },
    ]);
});
