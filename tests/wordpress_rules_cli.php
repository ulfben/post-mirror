<?php

/**
 * Test helper: run the plugin's post and media lookup or draft creation rules.
 * Reads one JSON request on stdin and prints one JSON result after a marker.
 */

$input = json_decode(stream_get_contents(STDIN), true);
try {
    $action = $input['action'] ?? '';
    if ($action === 'find_post') {
        $result = pmir_find_post((string) $input['urn'], (string) $input['slug']);
    } elseif ($action === 'find_image') {
        $result = pmir_find_media((string) $input['post_urn'], (string) $input['image_urn']);
    } elseif ($action === 'create_draft') {
        if (isset($input['raw'])) {
            $raw = $input['raw'];
            $job = (object) [
                'urn' => (string) $raw['id'],
                'payload' => wp_json_encode($raw),
                'published_ms' => (int) $raw['publishedAt'],
            ];
            $result = ['id' => pmir_create_post($job)];
        } else {
            $result = ['id' => pmir_save_post(
                (string) $input['urn'],
                (string) $input['title'],
                (string) $input['content'],
                (string) $input['date_gmt'],
                (int) ($input['featured_id'] ?? 0),
                (int) $input['author'],
                (int) $input['category'],
                (int) $input['tag'],
            )];
        }
    } else {
        throw new InvalidArgumentException('Unknown test action');
    }
    echo "--PMIR-JSON--\n", wp_json_encode($result), "\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
