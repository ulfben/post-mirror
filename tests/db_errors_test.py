"""Prove queue writes and deciding reads fail loudly, including a real deadlock."""

import json
import select
import subprocess
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent
LAB = REPO / "lab"
JOB_URN = "urn:li:share:8501"
SEEN_URN = "urn:li:share:8502"


def compose(*args, env=None, input_text=None):
    return subprocess.run(
        ["docker", "compose", *args],
        cwd=LAB,
        text=True,
        input=input_text,
        env=env,
        capture_output=True,
        check=False,
    )


def php_eval(code):
    result = compose("run", "--rm", "-T", "cli", "wp", "eval", code)
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    return json.loads(result.stdout.strip().splitlines()[-1])


def run_unit():
    result = compose("run", "--rm", "-T", "cli", "wp", "eval-file", "/tests/db_errors_cli.php")
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    summary = json.loads(result.stdout.strip().splitlines()[-1])
    assert summary.get("ok") is True, summary
    print(f"PASS database writes and reads ({summary['checks']} checks)")


SETUP = """
global $wpdb;
$seen_table = pmir_table('seen_posts');
foreach (['urn:li:share:8501', 'urn:li:share:8502'] as $urn) {
    $wpdb->delete(pmir_table('jobs'), ['urn' => $urn]);
    $wpdb->delete(pmir_table('images'), ['post_urn' => $urn]);
    $wpdb->delete(pmir_table('links'), ['post_urn' => $urn]);
    $wpdb->delete($seen_table, ['urn' => $urn]);
    $wpdb->delete(pmir_table('requests'), ['urn' => $urn]);
    $posts = get_posts([
        'post_type' => 'post', 'post_status' => 'any', 'numberposts' => -1,
        'meta_key' => '_linkedin_mirror_source', 'meta_value' => $urn, 'fields' => 'ids',
    ]);
    foreach ($posts as $id) {
        wp_delete_post((int) $id, true);
    }
    $media = get_posts([
        'post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => -1,
        'meta_key' => '_linkedin_mirror_post_source', 'meta_value' => $urn, 'fields' => 'ids',
    ]);
    foreach ($media as $id) {
        wp_delete_attachment((int) $id, true);
    }
}
$wpdb->query("DELETE FROM $seen_table WHERE urn LIKE 'urn:li:share:860%'");
$wpdb->insert($seen_table, [
    'urn' => '__SEEN__', 'outcome' => 'rejected', 'reason' => 'deadlock holder',
    'first_seen' => 1, 'last_seen' => 1, 'seen' => 1,
]);
for ($i = 1; $i <= 40; $i++) {
    $wpdb->insert($seen_table, [
        'urn' => sprintf('urn:li:share:860%02d', $i), 'outcome' => 'skipped', 'reason' => 'filler',
        'first_seen' => 1, 'last_seen' => 1, 'seen' => 1,
    ]);
}
update_option('pmir_organization', 'urn:li:organization:123456');
update_option('pmir_author', 1);
update_option('pmir_test_no_loopback', 1, false);
update_option('pmir_test_no_cron', 1, false);
echo json_encode(['seen' => (int) $wpdb->get_var("SELECT COUNT(*) FROM $seen_table")]);
""".replace("__SEEN__", SEEN_URN)

CLEANUP = """
global $wpdb;
$seen_table = pmir_table('seen_posts');
foreach (['urn:li:share:8501', 'urn:li:share:8502'] as $urn) {
    $wpdb->delete(pmir_table('jobs'), ['urn' => $urn]);
    $wpdb->delete(pmir_table('images'), ['post_urn' => $urn]);
    $wpdb->delete(pmir_table('links'), ['post_urn' => $urn]);
    $wpdb->delete($seen_table, ['urn' => $urn]);
    $wpdb->delete(pmir_table('requests'), ['urn' => $urn]);
    $posts = get_posts([
        'post_type' => 'post', 'post_status' => 'any', 'numberposts' => -1,
        'meta_key' => '_linkedin_mirror_source', 'meta_value' => $urn, 'fields' => 'ids',
    ]);
    foreach ($posts as $id) {
        wp_delete_post((int) $id, true);
    }
    $media = get_posts([
        'post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => -1,
        'meta_key' => '_linkedin_mirror_post_source', 'meta_value' => $urn, 'fields' => 'ids',
    ]);
    foreach ($media as $id) {
        wp_delete_attachment((int) $id, true);
    }
}
$wpdb->query("DELETE FROM $seen_table WHERE urn LIKE 'urn:li:share:860%'");
delete_option('pmir_test_no_loopback');
delete_option('pmir_test_no_cron');
echo 1;
"""


def start_helper(prefix):
    process = subprocess.Popen(
        [
            "docker",
            "compose",
            "run",
            "--rm",
            "-T",
            "cli",
            "php",
            "/tests/db_deadlock_helper.php",
            prefix,
            SEEN_URN,
            JOB_URN,
        ],
        cwd=LAB,
        text=True,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
    )
    assert process.stdout is not None
    ready, _, _ = select.select([process.stdout], [], [], 25)
    line = process.stdout.readline().strip() if ready else ""
    if line != "locked":
        process.kill()
        _, stderr = process.communicate()
        raise AssertionError(f"deadlock helper did not lock rows: {line!r} {stderr}")
    return process


def verify_deadlock_rolled_back():
    summary = php_eval(
        """
global $wpdb;
$in = "'urn:li:share:8501','urn:li:share:8502'";
$jobs = pmir_table('jobs');
$images = pmir_table('images');
$links = pmir_table('links');
$requests = pmir_table('requests');
$seen = pmir_table('seen_posts');
echo json_encode([
    'jobs' => (int) $wpdb->get_var("SELECT COUNT(*) FROM $jobs WHERE urn IN ($in)"),
    'images' => (int) $wpdb->get_var("SELECT COUNT(*) FROM $images WHERE post_urn IN ($in)"),
    'links' => (int) $wpdb->get_var("SELECT COUNT(*) FROM $links WHERE post_urn IN ($in)"),
    'requests' => (int) $wpdb->get_var("SELECT COUNT(*) FROM $requests WHERE urn IN ($in)"),
    'holder' => $wpdb->get_row(
        "SELECT outcome, reason, seen FROM $seen WHERE urn = 'urn:li:share:8502'",
        ARRAY_A
    ),
]);
"""
    )
    assert summary["jobs"] == 0, summary
    assert summary["images"] == 0, summary
    assert summary["links"] == 0, summary
    assert summary["requests"] == 0, summary
    assert summary["holder"] == {"outcome": "rejected", "reason": "deadlock holder", "seen": "1"}, summary


def test_deadlock():
    prefix = php_eval("global $wpdb; echo json_encode($wpdb->prefix);")
    try:
        for attempt in range(1, 4):
            php_eval(SETUP)
            helper = start_helper(prefix)
            try:
                result = compose("run", "--rm", "-T", "cli", "wp", "eval-file", "/tests/db_deadlock_cli.php")
                if result.returncode != 0:
                    raise SystemExit(result.stderr or result.stdout)
                payload = json.loads(result.stdout.strip().splitlines()[-1])
            finally:
                try:
                    helper.communicate(timeout=25)
                except subprocess.TimeoutExpired:
                    helper.kill()
                    helper.communicate()
            if payload["status"] == 200:
                continue
            assert payload["fired"] is True, payload
            assert payload["status"] == 503, payload
            assert "busy" in payload["data"]["error"].lower(), payload
            verify_deadlock_rolled_back()

            result = compose(
                "run",
                "--rm",
                "-T",
                "-e",
                "PMIR_DL_NO_FILTER=1",
                "cli",
                "wp",
                "eval-file",
                "/tests/db_deadlock_cli.php",
            )
            if result.returncode != 0:
                raise SystemExit(result.stderr or result.stdout)
            second = json.loads(result.stdout.strip().splitlines()[-1])
            assert second["status"] == 200, second
            assert second["fired"] is False, second
            assert second["data"]["accepted"] == 1, second
            assert second["data"]["skipped"] == 1, second
            state = php_eval(
                """
global $wpdb;
$jobs = pmir_table('jobs');
$seen = pmir_table('seen_posts');
echo json_encode([
    'jobs' => (int) $wpdb->get_var("SELECT COUNT(*) FROM $jobs WHERE urn = 'urn:li:share:8501'"),
    'job_state' => $wpdb->get_var("SELECT state FROM $jobs WHERE urn = 'urn:li:share:8501'"),
    'seen' => $wpdb->get_row(
        "SELECT outcome, seen FROM $seen WHERE urn = 'urn:li:share:8502'",
        ARRAY_A
    ),
    'fillers' => (int) $wpdb->get_var("SELECT COUNT(*) FROM $seen WHERE urn LIKE 'urn:li:share:860%'"),
]);
"""
            )
            assert state == {
                "jobs": 1,
                "job_state": "pending",
                "seen": {"outcome": "skipped", "seen": "2"},
                "fillers": 40,
            }, state
            print(f"PASS real deadlock (victim on attempt {attempt})")
            return
        raise AssertionError("the prepare transaction was never the deadlock victim")
    finally:
        php_eval(CLEANUP)


def prepare(*env):
    options = [part for name in env for part in ("-e", f"{name}=1")]
    return compose("run", "--rm", "-T", *options, "cli", "wp", "eval-file", "/tests/db_deadlock_cli.php")


def test_lost_connection():
    """A batch whose connection drops halfway saves nothing and is not reported as accepted."""
    try:
        php_eval(SETUP)
        result = prepare("PMIR_DL_KILL")
        assert '"status":200' not in result.stdout, result.stdout
        verify_deadlock_rolled_back()
        result = prepare("PMIR_DL_NO_FILTER")
        assert result.returncode == 0, result.stderr or result.stdout
        second = json.loads(result.stdout.strip().splitlines()[-1])
        assert second["status"] == 200 and second["data"]["accepted"] == 1, second
        print("PASS lost connection")
    finally:
        php_eval(CLEANUP)


def main():
    run_unit()
    test_deadlock()
    test_lost_connection()


if __name__ == "__main__":
    main()
