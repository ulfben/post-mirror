<?php

/**
 * Test helper: render a batch of posts through the plugin and print JSON.
 * Run with `wp eval-file`.
 */

$input = json_decode(stream_get_contents(STDIN), true);
if (!is_array($input) || !is_array($input['cases'] ?? null)) {
    fwrite(STDERR, "render_post_cli.php expects {cases: [...]} on stdin\n");
    exit(1);
}

$results = [];
foreach ($input['cases'] as $case) {
    $post = pmir_parse_post($case['raw'], $case['organization']);
    if ($post === null) {
        $results[$case['name']] = ['skipped' => true];
        continue;
    }
    $attachments = [];
    foreach ($case['attachments'] ?? [] as $attachment) {
        $attachments[] = [
            'urn' => $attachment['urn'],
            'id' => (int) $attachment['id'],
            'url' => $attachment['url'],
        ];
    }
    $stubs = $case['stubs'] ?? [];
    $resolver = static function ($url) use ($stubs) {
        if (array_key_exists($url, $stubs)) {
            return $stubs[$url];
        }
        return [$url, $url];
    };
    [$title, $content, $featured] = pmir_render_post(
        $post,
        $attachments,
        $resolver,
        array_key_exists('omit_trailing_people', $case) ? (bool) $case['omit_trailing_people'] : true,
    );
    $results[$case['name']] = [
        'title' => $title,
        'content' => $content,
        'featured' => $featured,
    ];
}

echo json_encode($results, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
