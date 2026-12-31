<?php

/**
 * Test-only reads of the requests table.
 */
function pmir_test_is_requested(mixed $urn): bool
{
    global $wpdb;
    $source = $wpdb->get_var($wpdb->prepare(
        "SELECT requested_by FROM {$wpdb->prefix}pmir_requests WHERE urn = %s",
        (string) $urn,
    ));
    $error = trim((string) $wpdb->last_error);
    if ($error !== '') {
        throw new RuntimeException($error);
    }
    return $source !== null;
}
