<?php

/**
 * One /prepare request that contends with tests/db_deadlock_helper.php.
 * Run with `wp eval-file /tests/db_deadlock_cli.php`.
 */

global $wpdb;
add_filter('pmir_inline_work', '__return_false');
$job_urn = (string) (getenv('PMIR_DL_JOB') ?: 'urn:li:share:8501');
$seen_urn = (string) (getenv('PMIR_DL_SEEN') ?: 'urn:li:share:8502');
$prefix = preg_quote($wpdb->prefix, '/');
$GLOBALS['pmir_dl_fired'] = false;
$held = $wpdb->get_var("SELECT GET_LOCK('pmir_dl_go', 0)");
if ((string) $held !== '1') {
    fwrite(STDERR, "could not hold pmir_dl_go\n");
    exit(1);
}
usleep(250000);
if (getenv('PMIR_DL_NO_FILTER') !== '1') {
    $filter = function ($query) use (&$filter, $prefix, $seen_urn): string {
        $normal = (string) preg_replace('/\s+/', ' ', (string) $query);
        if (preg_match("/^INSERT INTO {$prefix}pmir_seen_posts .*" . preg_quote($seen_urn, '/') . '/', $normal) !== 1) {
            return $query;
        }
        if (!$GLOBALS['pmir_dl_fired']) {
            $GLOBALS['pmir_dl_fired'] = true;
            remove_filter('query', $filter);
            global $wpdb;
            if (getenv('PMIR_DL_KILL') === '1') {
                // The server drops this connection in the middle of the batch.
                $other = new mysqli(DB_HOST, DB_USER, DB_PASSWORD);
                $other->query('KILL ' . mysqli_thread_id($wpdb->dbh));
                return $query;
            }
            $wpdb->get_var("SELECT RELEASE_LOCK('pmir_dl_go')");
        }
        return $query;
    };
    add_filter('query', $filter);
}
$org = 'urn:li:organization:123456';
$post = static fn(string $urn, string $author, string $commentary): array => [
    'id' => $urn,
    'author' => $author,
    'visibility' => 'PUBLIC',
    'lifecycleState' => 'PUBLISHED',
    'publishedAt' => 1600000000000,
    'commentary' => $commentary,
    'content' => [],
];
$payload = [
    'requested_ids' => [$job_urn, $seen_urn],
    'response' => [
        'results' => [
            $job_urn => $post($job_urn, $org, "Deadlock post\n\nBody."),
            $seen_urn => $post($seen_urn, 'urn:li:organization:999', 'Skipped during deadlock'),
        ],
        'statuses' => [],
        'errors' => [],
    ],
];
$request = new WP_REST_Request('POST', '/post-mirror/v1/prepare');
$request->set_header('content-type', 'application/json');
$request->set_body(wp_json_encode($payload));
require_once '/tests/rest_route_helper.php';
$response = pmir_test_route_prepare($request);
if ($response instanceof WP_REST_Response) {
    $status = $response->get_status();
    $data = $response->get_data();
} else {
    $status = 200;
    $data = $response;
}
echo json_encode(['status' => $status, 'data' => $data, 'fired' => $GLOBALS['pmir_dl_fired']]), "\n";
