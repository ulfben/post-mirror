<?php

/**
 * Run synthetic /prepare payloads against the plugin for parity with Python.
 * Run with PMIR_PREPARE_CASES set to base64(JSON [{name, seed_requests, steps:[{body}]}]).
 */

$raw_cases = base64_decode((string) getenv('PMIR_PREPARE_CASES'), true);
$cases = json_decode((string) $raw_cases, true);
if (!is_array($cases)) {
    fwrite(STDERR, "Missing PMIR_PREPARE_CASES\n");
    exit(1);
}

global $wpdb;
add_filter('pmir_inline_work', '__return_false');
$saved_no_loopback = get_option('pmir_test_no_loopback', null);
$saved_org = get_option('pmir_organization', null);
$saved_author = get_option('pmir_author', null);
update_option('pmir_test_no_loopback', 1, false);
update_option('pmir_organization', 'urn:li:organization:123456');
update_option('pmir_author', 1);

function pmir_prepare_test_urns($value, &$urns)
{
    if (is_string($value)) {
        if (preg_match('/^urn:li:(?:share|ugcPost|image):[A-Za-z0-9_-]+$/D', $value)) {
            $urns[$value] = true;
        }
        return;
    }
    if (is_array($value) || is_object($value)) {
        foreach ((array) $value as $key => $item) {
            pmir_prepare_test_urns((string) $key, $urns);
            pmir_prepare_test_urns($item, $urns);
        }
    }
}

function pmir_prepare_test_clean($tables, $urns)
{
    global $wpdb;
    foreach ($urns as $urn) {
        $wpdb->delete($tables['jobs'], ['urn' => $urn]);
        $wpdb->delete($tables['images'], ['post_urn' => $urn]);
        $wpdb->delete($tables['links'], ['post_urn' => $urn]);
        $wpdb->delete($tables['seen_posts'], ['urn' => $urn]);
        $wpdb->delete($tables['requests'], ['urn' => $urn]);
    }
}

$tables = [
    'jobs' => pmir_table('jobs'),
    'images' => pmir_table('images'),
    'links' => pmir_table('links'),
    'seen_posts' => pmir_table('seen_posts'),
    'requests' => pmir_table('requests'),
];
$saved_rows = [];
foreach ($tables as $name => $table) {
    $saved_rows[$name] = $wpdb->get_results("SELECT * FROM $table", ARRAY_A);
    $wpdb->query("DELETE FROM $table");
}
$out = [];
register_shutdown_function(function () use ($tables, $saved_rows, $saved_no_loopback, $saved_org, $saved_author) {
    global $wpdb;
    foreach ($tables as $table) {
        $wpdb->query("DELETE FROM $table");
    }
    foreach ($saved_rows as $name => $rows) {
        foreach ($rows as $row) {
            $wpdb->insert($tables[$name], $row);
        }
    }
    if ($saved_no_loopback === null) {
        delete_option('pmir_test_no_loopback');
    } else {
        update_option('pmir_test_no_loopback', $saved_no_loopback, false);
    }
    foreach (['pmir_organization' => $saved_org, 'pmir_author' => $saved_author] as $name => $value) {
        if ($value === null) {
            delete_option($name);
        } else {
            update_option($name, $value);
        }
    }
});

foreach ($cases as $case) {
    $urns = [];
    foreach ($case['seed_requests'] ?? [] as [$urn, $timestamp]) {
        $urns[$urn] = true;
    }
    foreach ($case['steps'] as $step) {
        pmir_prepare_test_urns(json_decode($step['body'], true), $urns);
    }
    $urns = array_keys($urns);
    foreach ($tables as $table) {
        $wpdb->query("DELETE FROM $table");
    }
    foreach ($case['seed_requests'] ?? [] as [$urn, $timestamp]) {
        $wpdb->insert($tables['requests'], ['urn' => $urn, 'requested_at' => (int) $timestamp]);
    }
    $responses = [];
    foreach ($case['steps'] as $step) {
        $request = new WP_REST_Request('POST', '/post-mirror/v1/prepare');
        $request->set_header('content-type', 'application/json');
        $request->set_body($step['body']);
        require_once '/tests/rest_route_helper.php';
        $response = pmir_test_route_prepare($request);
        if ($response instanceof WP_REST_Response) {
            $responses[] = ['status' => $response->get_status(), 'data' => $response->get_data()];
        } else {
            $responses[] = ['status' => 200, 'data' => $response];
        }
    }
    $jobs = [];
    $images = [];
    $seen = [];
    $requests = [];
    foreach ($urns as $urn) {
        $job = $wpdb->get_row($wpdb->prepare("SELECT urn, state, attempts, error FROM {$tables['jobs']} WHERE urn = %s", $urn));
        if ($job) {
            $jobs[] = [
                'urn' => (string) $job->urn,
                'state' => (string) $job->state,
                'attempts' => (int) $job->attempts,
                'error' => $job->error,
                'ready' => (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$tables['images']} WHERE post_urn = %s AND attachment_id IS NULL",
                    $urn,
                )) === 0 && (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$tables['links']} WHERE post_urn = %s AND resolved = 0",
                    $urn,
                )) === 0,
            ];
        }
        foreach ($wpdb->get_results($wpdb->prepare(
            "SELECT post_urn, position, urn, url, expires, attachment_id, unavailable FROM {$tables['images']} WHERE post_urn = %s ORDER BY position",
            $urn,
        )) as $image) {
            $images[] = [
                'post_urn' => (string) $image->post_urn,
                'position' => (int) $image->position,
                'urn' => (string) $image->urn,
                'url' => $image->url,
                'expires' => $image->expires === null ? null : (int) $image->expires,
                'attachment_id' => $image->attachment_id === null ? null : (int) $image->attachment_id,
                'unavailable' => (int) $image->unavailable,
            ];
        }
        $row = $wpdb->get_row($wpdb->prepare("SELECT urn, outcome, reason, seen FROM {$tables['seen_posts']} WHERE urn = %s", $urn));
        if ($row) {
            $seen[] = ['urn' => (string) $row->urn, 'outcome' => (string) $row->outcome, 'reason' => (string) $row->reason, 'seen' => (int) $row->seen];
        }
        $requested = $wpdb->get_var($wpdb->prepare("SELECT urn FROM {$tables['requests']} WHERE urn = %s", $urn));
        if ($requested !== null) {
            $requests[] = (string) $requested;
        }
    }
    usort($jobs, fn($a, $b) => strcmp($a['urn'], $b['urn']));
    usort($images, fn($a, $b) => [$a['post_urn'], $a['position']] <=> [$b['post_urn'], $b['position']]);
    usort($seen, fn($a, $b) => strcmp($a['urn'], $b['urn']));
    sort($requests);
    $out[$case['name']] = [
        'responses' => $responses,
        'jobs' => $jobs,
        'images' => $images,
        'seen' => $seen,
        'requests' => $requests,
    ];
}

echo wp_json_encode($out), "\n";
