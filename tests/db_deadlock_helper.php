<?php

/**
 * Hold row locks for tests/db_errors_test.py's deadlock case.
 * Usage: php db_deadlock_helper.php <table-prefix> <seen-urn> <target-job-urn>
 */

[$script, $prefix, $holder_urn, $target_urn] = $argv;
$db = new mysqli(
    (string) (getenv('WORDPRESS_DB_HOST') ?: 'db'),
    (string) (getenv('WORDPRESS_DB_USER') ?: 'wordpress'),
    (string) (getenv('WORDPRESS_DB_PASSWORD') ?: ''),
    (string) (getenv('WORDPRESS_DB_NAME') ?: 'wordpress'),
);
if ($db->connect_error) {
    fwrite(STDERR, "connect failed: {$db->connect_error}\n");
    exit(1);
}
$seen = $db->real_escape_string($prefix . 'pmir_seen_posts');
$jobs = $db->real_escape_string($prefix . 'pmir_jobs');
$db->begin_transaction();
// Modify every row so this transaction outweighs the prepare transaction in
// InnoDB's deadlock victim choice, and lock the row the prepare request needs.
$result = $db->query("UPDATE `$seen` SET seen = seen + 1");
if ($result === false) {
    fwrite(STDERR, "lock seen failed: {$db->error}\n");
    exit(1);
}
echo "locked\n";
flush();
// The prepare request holds pmir_dl_go from before it runs until its query
// filter fires on the seen_posts insert. Wait for it to hold the lock, then
// wait for it to release as the signal to contend for the job row.
$deadline = microtime(true) + 25;
$used = null;
while (microtime(true) < $deadline) {
    $result = $db->query("SELECT IS_USED_LOCK('pmir_dl_go')");
    if ($result === false) {
        fwrite(STDERR, "IS_USED_LOCK failed: {$db->error}\n");
        $db->rollback();
        exit(1);
    }
    $row = $result->fetch_row();
    $result->free();
    if ($row !== null && $row[0] !== null) {
        $used = $row[0];
        break;
    }
    usleep(5000);
}
if ($used === null) {
    fwrite(STDERR, "the prepare request never held pmir_dl_go\n");
    $db->rollback();
    exit(1);
}
$result = $db->query("SELECT GET_LOCK('pmir_dl_go', 20)");
$row = $result === false ? null : $result->fetch_row();
if ($result instanceof mysqli_result) {
    $result->free();
}
if ($row === null || (int) $row[0] !== 1) {
    fwrite(STDERR, "no signal from the prepare request\n");
    $db->rollback();
    exit(1);
}
$db->query("SELECT RELEASE_LOCK('pmir_dl_go')");
$target = $db->real_escape_string($target_urn);
$result = $db->query("SELECT urn FROM `$jobs` WHERE urn = '$target' FOR UPDATE");
if ($result === false) {
    echo "victim\n";
} else {
    $result->free();
    echo "locked target\n";
}
$db->rollback();
