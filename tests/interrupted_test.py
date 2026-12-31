"""Recover an image upload and a post creation after the request is killed."""

import json
import subprocess
import time
from pathlib import Path

LAB = Path(__file__).resolve().parent.parent / "lab"
ORG = "urn:li:organization:123456"


def compose(*args, input_text=None):
    return subprocess.run(
        ["docker", "compose", *args],
        cwd=LAB,
        text=True,
        input=input_text,
        capture_output=True,
        check=False,
    )


def php_json(code):
    result = compose("run", "--rm", "-T", "cli", "wp", "--path=/var/www/html", "eval", code)
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    return json.loads(result.stdout.strip().splitlines()[-1])


def interrupt(urn):
    result = compose(
        "run",
        "--rm",
        "-T",
        "-e",
        f"PMIR_INTERRUPT_URN={urn}",
        "cli",
        "wp",
        "--path=/var/www/html",
        "eval-file",
        "/tests/interrupt_cli.php",
    )
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    assert "interrupted" in result.stdout, (result.stdout, result.stderr)


def remove_queue(urn):
    php_json(
        """
        global $wpdb;
        $urn = __URN__;
        $wpdb->delete(pmir_table('jobs'), ['urn' => $urn]);
        $wpdb->delete(pmir_table('images'), ['post_urn' => $urn]);
        $wpdb->delete(pmir_table('links'), ['post_urn' => $urn]);
        $wpdb->delete(pmir_table('seen_posts'), ['urn' => $urn]);
        echo 1;
        """.replace("__URN__", json.dumps(urn)),
    )


def remove_posts(title, post_type):
    php_json(
        """
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type=%s AND post_title=%s",
            __TYPE__, __TITLE__
        ));
        foreach ($ids as $id) {
            if (__TYPE__ === 'attachment') {
                wp_delete_attachment((int) $id, true);
            } else {
                wp_delete_post((int) $id, true);
            }
        }
        echo 1;
        """.replace("__TYPE__", json.dumps(post_type)).replace("__TITLE__", json.dumps(title)),
    )


def set_option(name, value):
    if value is None:
        php_json("delete_option(" + json.dumps(name) + "); echo 1;")
    else:
        encoded = json.dumps(json.dumps(value))
        php_json("update_option(" + json.dumps(name) + ", json_decode(" + encoded + ", true), false); echo 1;")


def image_media_title(post_urn, image_urn):
    return php_json(
        "echo json_encode(pmir_media_title(" + json.dumps(post_urn) + ", " + json.dumps(image_urn) + ", 1));"
    )


def image_test():
    urn = "urn:li:share:7101"
    image_urn = "urn:li:image:IntAttach7101"
    post_title = "Interrupted image post"
    media_title = image_media_title(urn, image_urn)

    def remove():
        remove_queue(urn)
        remove_posts(media_title, "attachment")
        remove_posts(post_title, "post")

    remove()
    saved = php_json(
        "echo json_encode([get_option('pmir_test_http', null), get_option('pmir_test_no_loopback', null)]);"
    )
    try:
        php_json(
            """
            global $wpdb;
            update_option('pmir_test_http', [], false);
            update_option('pmir_test_no_loopback', 1, false);
            $urn = __URN__;
            $payload = [
                'id' => $urn,
                'author' => __ORG__,
                'visibility' => 'PUBLIC',
                'lifecycleState' => 'PUBLISHED',
                'publishedAt' => 1600000710100,
                'commentary' => __TITLE__ . "\n\nBody.",
                'content' => ['media' => ['id' => __IMAGE__, 'altText' => 'Recovered alt']],
            ];
            $wpdb->insert(pmir_table('jobs'), [
                'urn' => $urn, 'payload' => wp_json_encode($payload), 'published_ms' => 1600000710100,
                'state' => 'pending', 'links_ready' => 1, 'last_progress' => time() - 3600,
            ]);
            $wpdb->insert(pmir_table('images'), [
                'post_urn' => $urn, 'position' => 1, 'urn' => __IMAGE__,
                'url' => 'https://fake.licdn.com/photo/interrupted', 'expires' => time() + 3600,
                'alt' => 'Recovered alt',
            ]);
            echo 1;
            """.replace("__URN__", json.dumps(urn))
            .replace("__ORG__", json.dumps(ORG))
            .replace("__TITLE__", json.dumps(post_title))
            .replace("__IMAGE__", json.dumps(image_urn)),
        )
        interrupt(urn)
        killed = php_json(
            """
            global $wpdb;
            $title = pmir_media_title(__URN__, __IMAGE__, 1);
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_type='attachment' AND post_title=%s", $title
            ));
            $image = $wpdb->get_row($wpdb->prepare(
                'SELECT * FROM ' . pmir_table('images') . ' WHERE post_urn = %s AND position = 1', __URN__
            ));
            echo json_encode([
                'ids' => array_map('intval', $ids),
                'source' => $ids ? get_post_meta((int) $ids[0], '_linkedin_mirror_image_source', true) : null,
                'file_meta' => $ids ? get_post_meta((int) $ids[0], '_wp_attached_file', true) : null,
                'attachment_id' => $image ? $image->attachment_id : null,
            ]);
            """.replace("__URN__", json.dumps(urn)).replace("__IMAGE__", json.dumps(image_urn)),
        )
        assert killed["ids"] and len(killed["ids"]) == 1, killed
        assert killed["attachment_id"] is None, killed
        assert killed["source"] == "" and killed["file_meta"] == "", killed

        found = php_json(
            """
            $found = pmir_find_media(__URN__, __IMAGE__);
            $id = (int) $found['id'];
            echo json_encode([
                'id' => $id,
                'source' => get_post_meta($id, '_linkedin_mirror_image_source', true),
                'post_source' => get_post_meta($id, '_linkedin_mirror_post_source', true),
                'file_meta' => get_post_meta($id, '_wp_attached_file', true),
                'readable' => is_readable((string) get_attached_file($id)),
            ]);
            """.replace("__URN__", json.dumps(urn)).replace("__IMAGE__", json.dumps(image_urn)),
        )
        assert found["id"] == killed["ids"][0], found
        assert found["source"] == image_urn and found["post_source"] == urn, found
        assert found["file_meta"] and found["readable"], found

        retried = php_json(
            """
            global $wpdb;
            $job = $wpdb->get_row($wpdb->prepare(
                'SELECT * FROM ' . pmir_table('jobs') . ' WHERE urn = %s', __URN__
            ));
            pmir_step($job);
            $image = $wpdb->get_row($wpdb->prepare(
                'SELECT * FROM ' . pmir_table('images') . ' WHERE post_urn = %s AND position = 1', __URN__
            ));
            $id = (int) $image->attachment_id;
            $meta = wp_get_attachment_metadata($id);
            $job = $wpdb->get_row($wpdb->prepare(
                'SELECT * FROM ' . pmir_table('jobs') . ' WHERE urn = %s', __URN__
            ));
            echo json_encode([
                'attachment_id' => $id,
                'count' => (int) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='attachment' AND post_title=%s",
                    pmir_media_title(__URN__, __IMAGE__, 1)
                )),
                'alt' => get_post_meta($id, '_wp_attachment_image_alt', true),
                'readable' => is_readable((string) get_attached_file($id)),
                'metadata_file' => is_array($meta) ? ($meta['file'] ?? '') : '',
                'metadata_sizes' => is_array($meta) && !empty($meta['sizes']),
                'attempts' => (int) $job->attempts,
                'progress' => (int) $job->last_progress,
            ]);
            """.replace("__URN__", json.dumps(urn)).replace("__IMAGE__", json.dumps(image_urn)),
        )
        assert retried["attachment_id"] == killed["ids"][0], retried
        assert retried["count"] == 1, retried
        assert retried["alt"] == "Recovered alt", retried
        assert retried["readable"] and retried["metadata_file"] and retried["metadata_sizes"], retried
        assert retried["attempts"] == 0 and retried["progress"] > 0, retried
    finally:
        remove()
        set_option("pmir_test_http", saved[0])
        set_option("pmir_test_no_loopback", saved[1])


def web_php(code):
    result = compose("exec", "-T", "--user", "33:33", "web", "php", "-r", code)
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    return result.stdout


def web_wp_php(code):
    script = '<?php\nrequire "/var/www/html/wp-load.php";\n' + code
    result = compose("exec", "-T", "--user", "33:33", "web", "php", input_text=script)
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    lines = [line for line in result.stdout.splitlines() if line.strip()]
    return json.loads(lines[-1]) if lines else None


def marker_path(tag, kind):
    return f"/var/www/html/wp-content/uploads/pmir-lock-{tag}-{kind}"


def wait_for_marker(tag, kind, timeout=30):
    path = marker_path(tag, kind)
    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        if web_php(f"echo file_exists({json.dumps(path)}) ? '1' : '0';").strip() == "1":
            return
        time.sleep(0.1)
    raise AssertionError(f"timed out waiting for {path}")


def make_marker(tag, kind):
    path = marker_path(tag, kind)
    web_php(f"file_put_contents({json.dumps(path)}, '1');")


def clear_markers(tag):
    for kind in ("ready", "release"):
        path = marker_path(tag, kind)
        web_php(f"@unlink({json.dumps(path)});")


def worker_script():
    path = Path(__file__).resolve().parent / "lock_download_cli.php"
    body = path.read_text().split("\n", 1)[1]
    return '<?php\nrequire "/var/www/html/wp-load.php";\n' + body


def start_worker(mode, tag, url):
    process = subprocess.Popen(
        [
            "docker",
            "compose",
            "exec",
            "-T",
            "--user",
            "33:33",
            "-e",
            f"PMIR_LOCK_MODE={mode}",
            "-e",
            f"PMIR_LOCK_TAG={tag}",
            "-e",
            f"PMIR_LOCK_URL={url}",
            "web",
            "php",
        ],
        cwd=LAB,
        text=True,
        stdin=subprocess.PIPE,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
    )
    assert process.stdin is not None
    process.stdin.write(worker_script())
    process.stdin.close()
    return process


def finish_worker(process, timeout=40):
    process.wait(timeout=timeout)
    stdout = process.stdout.read() if process.stdout is not None else ""
    stderr = process.stderr.read() if process.stderr is not None else ""
    if process.returncode != 0:
        raise AssertionError(f"worker failed ({process.returncode}): {stdout} {stderr}")
    return json.loads(stdout.strip().splitlines()[-1])


def allow_takeover(urn):
    web_wp_php(
        "global $wpdb; $wpdb->update(pmir_table('jobs'), ['retry_at' => 0], ['urn' => "
        + json.dumps(urn)
        + "]); echo json_encode(true);"
    )


def seed_lock_job(urn, image_urn, post_title, image_url, published_ms):
    web_wp_php(
        """
        global $wpdb;
        $urn = __URN__;
        $payload = [
            'id' => $urn,
            'author' => __ORG__,
            'visibility' => 'PUBLIC',
            'lifecycleState' => 'PUBLISHED',
            'publishedAt' => __PUBLISHED__,
            'commentary' => __TITLE__ . "\n\nBody.",
            'content' => ['media' => ['id' => __IMAGE__, 'altText' => 'Locked alt']],
        ];
        $wpdb->query("UPDATE " . pmir_table('jobs') . " SET state = 'test_paused' WHERE state = 'pending'");
        $wpdb->insert(pmir_table('jobs'), [
            'urn' => $urn, 'payload' => wp_json_encode($payload), 'published_ms' => __PUBLISHED__,
            'state' => 'pending', 'links_ready' => 1, 'last_progress' => time() - 3600,
        ]);
        $wpdb->insert(pmir_table('images'), [
            'post_urn' => $urn, 'position' => 1, 'urn' => __IMAGE__,
            'url' => __URL__, 'expires' => time() + 3600, 'alt' => 'Locked alt',
        ]);
        echo json_encode(true);
        """.replace("__URN__", json.dumps(urn))
        .replace("__ORG__", json.dumps(ORG))
        .replace("__PUBLISHED__", str(published_ms))
        .replace("__TITLE__", json.dumps(post_title))
        .replace("__IMAGE__", json.dumps(image_urn))
        .replace("__URL__", json.dumps(image_url)),
    )


def lock_job_state(urn, media_title, post_title):
    return web_wp_php(
        """
        global $wpdb;
        $image = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . pmir_table('images') . ' WHERE post_urn = %s AND position = 1', __URN__
        ));
        $job = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . pmir_table('jobs') . ' WHERE urn = %s', __URN__
        ));
        $attachments = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type='attachment' AND post_title=%s", __MEDIA__
        ));
        $posts = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type='post' AND post_title=%s", __TITLE__
        ));
        $lock = 'pmir_' . md5($wpdb->dbname . $wpdb->prefix);
        echo json_encode([
            'attachments' => array_map('intval', $attachments),
            'posts' => array_map('intval', $posts),
            'attachment_id' => $image ? (int) $image->attachment_id : null,
            'job_state' => $job ? $job->state : null,
            'wp_id' => $job ? (int) $job->wp_id : 0,
            'last_run' => get_option('pmir_last_run', null),
            'lock_free' => (int) $wpdb->get_var($wpdb->prepare('SELECT IS_FREE_LOCK(%s)', $lock)) === 1,
        ]);
        """.replace("__URN__", json.dumps(urn))
        .replace("__MEDIA__", json.dumps(media_title))
        .replace("__TITLE__", json.dumps(post_title)),
    )


def lock_test():
    cases = [
        ("7201", "urn:li:share:7201", "urn:li:image:IntLock7201", "Locked image without takeover"),
        ("7202", "urn:li:share:7202", "urn:li:image:IntLock7202", "Locked image after takeover"),
        ("7203", "urn:li:share:7203", "urn:li:image:IntLock7203", "Locked image while another worker runs"),
    ]
    urls = {tag: f"https://fake.licdn.com/photo/lock-{tag}" for tag, _, _, _ in cases}
    media_titles = {tag: image_media_title(urn, image_urn) for tag, urn, image_urn, _ in cases}

    def clean():
        for tag, urn, _, title in cases:
            for kind in ("ready", "release"):
                web_php(f"@unlink({json.dumps(marker_path(tag, kind))});")
            web_wp_php(
                """
                global $wpdb;
                $wpdb->delete(pmir_table('jobs'), ['urn' => __URN__]);
                $wpdb->delete(pmir_table('images'), ['post_urn' => __URN__]);
                $wpdb->delete(pmir_table('links'), ['post_urn' => __URN__]);
                $wpdb->delete(pmir_table('seen_posts'), ['urn' => __URN__]);
                foreach ($wpdb->get_col($wpdb->prepare(
                    "SELECT ID FROM {$wpdb->posts} WHERE post_type='post' AND post_title=%s", __TITLE__
                )) as $id) {
                    wp_delete_post((int) $id, true);
                }
                echo json_encode(true);
                """.replace("__URN__", json.dumps(urn)).replace("__TITLE__", json.dumps(title)),
            )
            web_wp_php(
                """
                foreach (get_posts([
                    'post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => -1,
                    'meta_key' => '_linkedin_mirror_post_source', 'meta_value' => __URN__, 'fields' => 'ids',
                ]) as $id) {
                    wp_delete_attachment((int) $id, true);
                }
                echo json_encode(true);
                """.replace("__URN__", json.dumps(urn)),
            )

    saved = web_wp_php(
        "echo json_encode([get_option('pmir_test_no_loopback', null), get_option('pmir_last_run', null)]);"
    )
    try:
        clean()
        web_wp_php("update_option('pmir_test_no_loopback', 1, false); echo json_encode(true);")

        for tag, urn, image_urn, title in cases:
            media_title = media_titles[tag]
            url = urls[tag]
            seed_lock_job(urn, image_urn, title, url, 1600000720000 + int(tag))

            if tag == "7201":
                web_wp_php("delete_option('pmir_last_run'); echo json_encode(true);")
                worker = start_worker("kill", tag, url)
                wait_for_marker(tag, "ready")
                make_marker(tag, "release")
                finish_worker(worker)
                state = lock_job_state(urn, media_title, title)
                assert len(state["attachments"]) == 1 and len(state["posts"]) == 1, state
                assert state["job_state"] == "imported" and state["wp_id"] == state["posts"][0], state
                assert state["attachment_id"] == state["attachments"][0], state
                assert state["lock_free"], state
                assert state["last_run"] is not None and state["last_run"]["steps"] == 2, state

            if tag == "7202":
                web_wp_php("delete_option('pmir_last_run'); echo json_encode(true);")
                killed = start_worker("kill", tag, url)
                wait_for_marker(tag, "ready")
                allow_takeover(urn)
                worker2 = start_worker("plain", tag, url)
                finish_worker(worker2)
                make_marker(tag, "release")
                finish_worker(killed)
                state = lock_job_state(urn, media_title, title)
                assert len(state["attachments"]) == 1, state
                assert len(state["posts"]) == 1, state
                assert state["job_state"] == "imported" and state["wp_id"] == state["posts"][0], state
                assert state["attachment_id"] in (None, state["attachments"][0]), state
                assert state["lock_free"], state

            if tag == "7203":
                sentinel = {"at": 1234567890, "steps": 0, "seconds": 0.0, "longest_step": 0.0, "peak_mb": 1}
                web_wp_php(
                    "update_option('pmir_last_run', json_decode("
                    + json.dumps(json.dumps(sentinel))
                    + ", true), false); echo json_encode(true);"
                )
                first_tag, second_tag = tag + "k", tag + "w"
                for worker_tag in (first_tag, second_tag):
                    for kind in ("ready", "release"):
                        web_php(f"@unlink({json.dumps(marker_path(worker_tag, kind))});")
                killed = start_worker("kill", first_tag, url)
                wait_for_marker(first_tag, "ready")
                allow_takeover(urn)
                worker2 = start_worker("hold", second_tag, url)
                wait_for_marker(second_tag, "ready")
                make_marker(first_tag, "release")
                finish_worker(killed)
                state = lock_job_state(urn, media_title, title)
                assert state["last_run"] == sentinel, state
                assert state["attachments"] == [] and state["posts"] == [], state
                make_marker(second_tag, "release")
                finish_worker(worker2)
                for worker_tag in (first_tag, second_tag):
                    for kind in ("ready", "release"):
                        web_php(f"@unlink({json.dumps(marker_path(worker_tag, kind))});")
                state = lock_job_state(urn, media_title, title)
                assert len(state["attachments"]) == 1 and len(state["posts"]) == 1, state
                assert state["job_state"] == "imported" and state["wp_id"] == state["posts"][0], state
                assert state["attachment_id"] == state["attachments"][0], state
                assert state["lock_free"], state
                assert state["last_run"]["steps"] == 2, state
    finally:
        clean()
        web_wp_php(
            """
            global $wpdb;
            $wpdb->query("UPDATE " . pmir_table('jobs') . " SET state = 'pending' WHERE state = 'test_paused'");
            echo json_encode(true);
            """
        )
        web_wp_php(
            "update_option('pmir_test_no_loopback', json_decode("
            + json.dumps(json.dumps(saved[0]))
            + ", true), false); echo json_encode(true);"
            if saved[0] is not None
            else "delete_option('pmir_test_no_loopback'); echo json_encode(true);"
        )
        web_wp_php(
            "update_option('pmir_last_run', json_decode("
            + json.dumps(json.dumps(saved[1]))
            + ", true), false); echo json_encode(true);"
            if saved[1] is not None
            else "delete_option('pmir_last_run'); echo json_encode(true);"
        )


def post_test():
    urn = "urn:li:share:7102"
    post_title = "Interrupted post creation"

    def remove():
        remove_queue(urn)
        remove_posts(post_title, "post")

    remove()
    try:
        php_json(
            """
            global $wpdb;
            $urn = __URN__;
            $payload = [
                'id' => $urn,
                'author' => __ORG__,
                'visibility' => 'PUBLIC',
                'lifecycleState' => 'PUBLISHED',
                'publishedAt' => 1600000710200,
                'commentary' => __TITLE__ . "\n\nBody.",
                'content' => [],
            ];
            $wpdb->insert(pmir_table('jobs'), [
                'urn' => $urn, 'payload' => wp_json_encode($payload), 'published_ms' => 1600000710200,
                'state' => 'pending', 'links_ready' => 1, 'last_progress' => time() - 3600,
            ]);
            echo 1;
            """.replace("__URN__", json.dumps(urn))
            .replace("__ORG__", json.dumps(ORG))
            .replace("__TITLE__", json.dumps(post_title)),
        )
        interrupt(urn)
        killed = php_json(
            """
            global $wpdb;
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_type='post' AND post_title=%s", __TITLE__
            ));
            $id = $ids ? (int) $ids[0] : 0;
            $job = $wpdb->get_row($wpdb->prepare(
                'SELECT * FROM ' . pmir_table('jobs') . ' WHERE urn = %s', __URN__
            ));
            echo json_encode([
                'ids' => array_map('intval', $ids),
                'status' => $id ? get_post_status($id) : null,
                'complete' => $id ? get_post_meta($id, '_linkedin_mirror_complete', true) : null,
                'source' => $id ? get_post_meta($id, '_linkedin_mirror_source', true) : null,
                'job_state' => $job ? $job->state : null,
            ]);
            """.replace("__URN__", json.dumps(urn)).replace("__TITLE__", json.dumps(post_title)),
        )
        assert killed["ids"] and len(killed["ids"]) == 1, killed
        assert killed["status"] == "draft" and killed["complete"] != "1", killed
        assert killed["source"] == "", killed
        assert killed["job_state"] == "pending", killed

        retried = php_json(
            """
            global $wpdb;
            $job = $wpdb->get_row($wpdb->prepare(
                'SELECT * FROM ' . pmir_table('jobs') . ' WHERE urn = %s', __URN__
            ));
            pmir_step($job);
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_type='post' AND post_title=%s", __TITLE__
            ));
            $id = $ids ? (int) $ids[0] : 0;
            $job = $wpdb->get_row($wpdb->prepare(
                'SELECT * FROM ' . pmir_table('jobs') . ' WHERE urn = %s', __URN__
            ));
            echo json_encode([
                'ids' => array_map('intval', $ids),
                'status' => $id ? get_post_status($id) : null,
                'complete' => $id ? get_post_meta($id, '_linkedin_mirror_complete', true) : null,
                'source' => $id ? get_post_meta($id, '_linkedin_mirror_source', true) : null,
                'job_state' => $job->state,
                'wp_id' => (int) $job->wp_id,
            ]);
            """.replace("__URN__", json.dumps(urn)).replace("__TITLE__", json.dumps(post_title)),
        )
        assert retried["ids"] == killed["ids"], retried
        assert retried["status"] == "pending" and retried["complete"] == "1", retried
        assert retried["source"] == urn, retried
        assert retried["job_state"] == "imported" and retried["wp_id"] == killed["ids"][0], retried
    finally:
        remove()


def main():
    image_test()
    post_test()
    lock_test()
    print("PASS interrupted upload and post recovery")


if __name__ == "__main__":
    main()
