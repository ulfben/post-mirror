"""Recover an image upload and a post creation after the request is killed."""

import json
import subprocess
from pathlib import Path

LAB = Path(__file__).resolve().parent.parent / "lab"
ORG = "urn:li:organization:123456"


def compose(*args):
    return subprocess.run(
        ["docker", "compose", *args],
        cwd=LAB,
        text=True,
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
    print("PASS interrupted upload and post recovery")


if __name__ == "__main__":
    main()
