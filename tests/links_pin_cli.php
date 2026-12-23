<?php

/**
 * Real cURL checks for DNS pinning. Runs in the web container against a
 * throwaway HTTP server on a temporary public-subnet network; see
 * tests/links_test.py.
 */

require '/var/www/html/wp-load.php';

$ip = (string) (getenv('PMIR_PIN_IP') ?: '93.184.216.2');
$unreachable = (string) (getenv('PMIR_UNREACHABLE_IP') ?: '93.184.216.99');

$checks = 0;
function pmir_pin_check($condition, $message)
{
    global $checks;
    $checks++;
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
}

function pmir_pin_action_count()
{
    if (!isset($GLOBALS['wp_filter']['http_api_curl']->callbacks)) {
        return 0;
    }
    $count = 0;
    foreach ($GLOBALS['wp_filter']['http_api_curl']->callbacks as $callbacks) {
        $count += count($callbacks);
    }
    return $count;
}

$ready = false;
for ($i = 0; $i < 100; $i++) {
    $fp = @fsockopen($ip, 80, $errno, $errstr, 0.1);
    if ($fp) {
        fclose($fp);
        $ready = true;
        break;
    }
    usleep(50000);
}
if (!$ready) {
    fwrite(STDERR, "FAIL: local HTTP server did not listen on $ip:80\n");
    exit(1);
}

// "localhost" is checked as the public address above. Its system DNS answer
// is 127.0.0.1, so only a connection pinned to the checked address can reach
// the local test server.
$target = $ip;
add_filter('pmir_resolve_host', static function ($filtered, $host) use (&$target) {
    if ($host === 'localhost' || $host === 'lnkd.in') {
        return [$target];
    }
    return $filtered;
}, 10, 2);
add_filter('http_request_host_is_external', static function ($external, $host) {
    return $host === 'localhost' ? true : $external;
}, 10, 2);

$before = pmir_pin_action_count();
$response = pmir_http_get_public('http://localhost/pin-check', 2, 4096, true);
$body = wp_remote_retrieve_body($response);
pmir_pin_check((int) wp_remote_retrieve_response_code($response) === 200, 'pinned GET returns 200');
pmir_pin_check(strpos($body, 'Pinned &amp; served locally') !== false, 'request reached the checked address, not system DNS');
pmir_pin_check(pmir_pin_action_count() === $before, 'pin hook removed after success');

[$location, $html] = pmir_fetch_html('http://localhost/pin-html', 2);
pmir_pin_check($location === null, 'fetch_html returns no redirect');
pmir_pin_check(pmir_page_headline($html) === 'Pinned & served locally', 'fetch_html reads the pinned page');
pmir_pin_check(pmir_pin_action_count() === $before, 'pin hook removed after fetch_html');

// A failed request must also remove the hook.
$target = $unreachable;
$failed = false;
try {
    pmir_http_get_public('http://localhost/pin-fail', 0.3, 1024);
} catch (Throwable $e) {
    $failed = true;
}
pmir_pin_check($failed, 'unreachable pinned address fails the request');
pmir_pin_check(pmir_pin_action_count() === $before, 'pin hook removed after failure');

// A request short-circuited before cURL was never pinned: keep the short link.
add_filter('pre_http_request', static function ($pre, $args, $url) {
    if ($url === 'https://lnkd.in/preempted') {
        return [
            'headers' => ['location' => 'http://localhost/redirected'],
            'body' => '',
            'response' => ['code' => 302, 'message' => 'Found'],
            'cookies' => [],
            'filename' => null,
        ];
    }
    if ($url === 'http://localhost/preempted') {
        return [
            'headers' => ['content-type' => 'text/html'],
            'body' => '<title>Should not be read</title>',
            'response' => ['code' => 200, 'message' => 'OK'],
            'cookies' => [],
            'filename' => null,
        ];
    }
    return $pre;
}, 5, 3);

$target = $ip;
$refused = false;
try {
    pmir_http_get_public('http://localhost/preempted', 1, 1024, true);
} catch (Throwable $e) {
    $refused = true;
}
pmir_pin_check($refused, 'request that bypasses cURL is refused');
pmir_pin_check(pmir_pin_action_count() === $before, 'pin hook removed after bypass');
pmir_pin_check(
    pmir_resolve_url('https://lnkd.in/preempted') === 'https://lnkd.in/preempted',
    'link that bypasses cURL keeps its short address',
);

echo json_encode(['ok' => true, 'checks' => $checks]), "\n";
