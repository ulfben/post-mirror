<?php

/**
 * Parse HTML cases with the plugin, for comparison with Python's HTMLParser.
 * Run with PMIR_HTML_CASES set to base64-encoded JSON {cases, big}.
 */

$payload = json_decode((string) base64_decode((string) getenv('PMIR_HTML_CASES')), true);
if (!is_array($payload) || !isset($payload['cases'], $payload['big'])) {
    fwrite(STDERR, "Missing PMIR_HTML_CASES\n");
    exit(1);
}
$parts = $payload['big'];
$big = str_repeat((string) $parts['chunk'], (int) $parts['repeat'])
    . (string) $parts['tail'] . str_repeat(' ', (int) $parts['pad']);
if (strlen($big) !== 512000) {
    fwrite(STDERR, "Big page is not 512000 bytes\n");
    exit(1);
}
$results = [];
foreach ($payload['cases'] as $html) {
    $results[] = [
        'headline' => pmir_page_headline($html),
        'interstitial' => (string) pmir_interstitial_target($html),
    ];
}
$before = memory_get_usage(false);
$started = microtime(true);
$big_headline = pmir_page_headline($big);
$seconds = microtime(true) - $started;
$peak = memory_get_peak_usage(false);
echo wp_json_encode([
    'results' => $results,
    'big' => [
        'headline' => $big_headline,
        'seconds' => $seconds,
        'before_mb' => $before / 1048576,
        'peak_mb' => $peak / 1048576,
    ],
]), "\n";
