<?php

/**
 * Run one worker step and end the process right after the next WordPress post
 * or attachment row is inserted, as a host kill would.
 * Run with `wp eval-file /tests/interrupt_cli.php` and PMIR_INTERRUPT_URN.
 */

global $wpdb;
$urn = (string) getenv('PMIR_INTERRUPT_URN');
$job = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . pmir_table('jobs') . ' WHERE urn = %s', $urn));
if ($job === null) {
    fwrite(STDERR, "job not found\n");
    exit(3);
}
$insert = "INSERT INTO `{$wpdb->posts}`";
$inserted = false;
add_filter('query', function ($query) use ($insert, &$inserted) {
    if (!is_string($query)) {
        return $query;
    }
    if (!$inserted) {
        if (strpos($query, $insert) === 0) {
            $inserted = true;
        }
        return $query;
    }
    echo "interrupted\n";
    exit(0);
}, 10, 1);
pmir_step($job);
fwrite(STDERR, "step finished without an interruption\n");
exit(2);
