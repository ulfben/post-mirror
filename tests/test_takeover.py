"""Take over a real Python queue in every state, then replay /prepare.

Builds the queue with linkedin_mirror.queue.Queue from the reference checkout,
runs tools/takeover.php through WP-CLI, and checks the plugin's tables and that
no post is imported twice or brought back after deletion.
"""

import json
import os
import subprocess
import sys
import tempfile
import time
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent
LAB = REPO / "lab"
REFERENCE = Path(os.environ.get("LWM_REFERENCE") or REPO / "reference")
ORG = "urn:li:organization:123456"
OTHER_ORG = "urn:li:organization:999999"
ENV = dict(line.split("=", 1) for line in (LAB / ".env").read_text().split())


def compose(*args, input_text=None):
    return subprocess.run(
        ["docker", "compose", *args], cwd=LAB, text=True, input=input_text, capture_output=True, check=False
    )


def php(code, *, web=False):
    args = (
        ["exec", "-T", "web", "php", "-r", 'require "/var/www/html/wp-load.php"; ' + code]
        if web
        else ["run", "--rm", "-T", "cli", "wp", "--path=/var/www/html", "eval", code]
    )
    result = compose(*args)
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    return json.loads(result.stdout.strip().splitlines()[-1])


def open_permissions(directory):
    """The reference Queue makes its directory and queue files private."""
    for root, _dirs, files in os.walk(directory):
        os.chmod(root, 0o755)
        for name in files:
            os.chmod(os.path.join(root, name), 0o644)


def error_line(result):
    lines = [line for line in result.stderr.splitlines() if line.startswith("Error: ")]
    assert len(lines) == 1, result.stderr
    return lines[0]


def takeover(queue_path, *extra):
    open_permissions(queue_path.parent)
    return compose(
        "run",
        "--rm",
        "-T",
        "-v",
        f"{REPO}:/repo:ro",
        "cli",
        "wp",
        "--path=/var/www/html",
        "eval-file",
        "/repo/tools/takeover.php",
        f"/tests/{queue_path.parent.name}/{queue_path.name}",
        *extra,
    )


def raw_post(urn, *, images=(), commentary="Synthetic post", author=ORG, reshare=False):
    content = {}
    if len(images) == 1:
        content = {"media": {"id": images[0], "altText": "First image"}}
    elif images:
        content = {"multiImage": {"images": [{"id": image} for image in images]}}
    post = {
        "id": urn,
        "author": author,
        "visibility": "PUBLIC",
        "lifecycleState": "PUBLISHED",
        "publishedAt": 1600000000000,
        "commentary": commentary,
        "content": content,
    }
    if reshare:
        post["reshareContext"] = {"parent": "urn:li:share:5"}
    return post


def create_wp_post(urn, status="publish"):
    return int(
        php(
            "$id = wp_insert_post(wp_slash(["
            "'post_type' => 'post', 'post_status' => " + json.dumps(status) + ","
            "'post_title' => 'Takeover test', 'post_content' => 'Test.',"
            "'meta_input' => ['_linkedin_mirror_source' => " + json.dumps(urn) + ","
            "'_linkedin_mirror_complete' => '1']"
            "]), true); if (is_wp_error($id)) { throw new RuntimeException($id->get_error_message()); } "
            "echo json_encode((int) $id);"
        )
    )


def create_wp_attachment(urn, image_urn):
    return int(
        php(
            "$upload = wp_upload_bits('takeover-' . uniqid() . '.png', null, base64_decode("
            + json.dumps("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=")
            + ")); if (!empty($upload['error'])) { throw new RuntimeException($upload['error']); }"
            "$id = wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => 'Takeover image',"
            "'post_status' => 'inherit'], $upload['file']);"
            "update_post_meta($id, '_linkedin_mirror_image_source', " + json.dumps(image_urn) + ");"
            "update_post_meta($id, '_linkedin_mirror_post_source', "
            + json.dumps(urn)
            + "); echo json_encode((int) $id);"
        )
    )


def cleanup(urns, posts=(), attachments=()):
    ids = json.dumps(list(posts) + list(attachments))
    php(
        "global $wpdb; $urns = " + json.dumps(list(urns)) + ";"
        "$ids = json_decode(" + json.dumps(ids) + ", true);"
        "foreach ($ids as $id) { if (get_post_type($id) === 'attachment') { wp_delete_attachment($id, true); }"
        " else { wp_delete_post($id, true); } }"
        "foreach ($urns as $urn) {"
        "  foreach (['jobs' => 'urn', 'images' => 'post_urn', 'links' => 'post_urn', 'seen_posts' => 'urn',"
        "            'requests' => 'urn'] as $table => $column) {"
        "    $name = pmir_table($table);"
        '    $wpdb->query($wpdb->prepare("DELETE FROM $name WHERE $column = %s", $urn));'
        "  }"
        "  foreach (get_posts(['post_type' => 'post', 'post_status' => 'any', 'numberposts' => -1,"
        "      'meta_key' => '_linkedin_mirror_source', 'meta_value' => $urn, 'fields' => 'ids']) as $id) {"
        "    wp_delete_post($id, true);"
        "  }"
        "  foreach (get_posts(['post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => -1,"
        "      'meta_key' => '_linkedin_mirror_post_source', 'meta_value' => $urn, 'fields' => 'ids']) as $id) {"
        "    wp_delete_attachment($id, true);"
        "  }"
        "}"
        "echo 1;"
    )


def plugin_rows(urns):
    return php(
        "global $wpdb; $urns = " + json.dumps(list(urns)) + '; $in = "\'" . implode("\',\'", $urns) . "\'";'
        "$out = [];"
        "foreach (['jobs', 'images', 'links', 'seen_posts', 'requests'] as $table) {"
        "  $name = pmir_table($table);"
        "  $column = in_array($table, ['jobs', 'seen_posts', 'requests'], true) ? 'urn' : 'post_urn';"
        '  $out[$table] = $wpdb->get_results("SELECT * FROM $name WHERE $column IN ($in) ORDER BY $column", ARRAY_A);'
        "}"
        "echo json_encode($out);"
    )


def route_prepare(body):
    token = ENV["MIRROR_TOKEN"]
    return php(
        "add_filter('pmir_inline_fallback', '__return_false');"
        "update_option('pmir_test_no_loopback', 1);"
        "$request = new WP_REST_Request('POST', '/post-mirror/v1/prepare');"
        "$request->set_header('content-type', 'application/json');"
        "$request->set_header('authorization', 'Bearer " + token + "');"
        "$request->set_body(wp_json_encode(json_decode(" + json.dumps(json.dumps(body)) + ", true)));"
        "$response = pmir_route_prepare($request);"
        "if ($response instanceof WP_REST_Response) {"
        "  echo wp_json_encode(['status' => $response->get_status(), 'data' => $response->get_data()]);"
        "} else {"
        "  echo wp_json_encode(['status' => 200, 'data' => $response]);"
        "};"
    )


def build_queue(
    path,
    *,
    posts,
    imported_posts,
    pending_urn,
    ready_urn,
    attached_urn,
    attachment_id,
    failed_urn,
    blocked_urn,
    short_urn,
    rejected_urn,
    requests,
):
    sys.path.insert(0, str(REFERENCE))
    from linkedin_mirror.queue import Queue

    queue = Queue(path, ORG)
    for urn, wp_id in imported_posts.items():
        queue.prepare({"results": {urn: posts[urn]}})
        queue.finish(urn, wp_id)
    # pending: image waiting for a download URL
    queue.prepare({"results": {pending_urn: posts[pending_urn]}})
    # ready: text-only
    queue.prepare({"results": {ready_urn: posts[ready_urn]}})
    # ready with an uploaded attachment recorded
    queue.prepare({"results": {attached_urn: posts[attached_urn]}})
    image = "urn:li:image:TakeoverAttached"
    queue.supply_images(
        {
            "results": {
                image: {
                    "id": image,
                    "status": "AVAILABLE",
                    "downloadUrl": "https://media.licdn.com/attached.png?signature=x",
                    "downloadUrlExpiresAt": int((time.time() + 3600) * 1000),
                }
            }
        }
    )
    queue.record_attachment(attached_urn, 1, attachment_id, "https://example.org/attached.png")
    queue.supply_images({"results": {}})
    # failed after five attempts
    queue.prepare({"results": {failed_urn: posts[failed_urn]}})
    with queue.connect() as db:
        db.execute("UPDATE jobs SET attempts=4 WHERE urn=?", (failed_urn,))
    queue.fail(failed_urn, "import: RuntimeError: simulated failure")
    # blocked after three unavailable image answers
    queue.prepare({"results": {blocked_urn: posts[blocked_urn]}})
    blocked_image = "urn:li:image:TakeoverBlocked"
    for _ in range(3):
        queue.supply_images({"results": {blocked_image: {"id": blocked_image, "status": "NOT_FOUND"}}})
    # seen skipped (short reshare) and rejected (503)
    queue.prepare({"results": {short_urn: posts[short_urn]}})
    queue.prepare({"results": {}, "errors": {rejected_urn: {"status": 503}}})
    for index, urn in enumerate(requests):
        queue.request(urn)
        with queue.connect() as db:
            db.execute("UPDATE requests SET requested_at=? WHERE urn=?", (1700000000 + index, urn))
    return queue


def main():
    base = int(time.time_ns() // 1000)
    make_urn = lambda number: f"urn:li:share:{base}{number:03d}"  # noqa: E731
    imported_gone = make_urn(1)
    imported_trashed = make_urn(2)
    pending = make_urn(3)
    ready = make_urn(4)
    attached = make_urn(5)
    failed = make_urn(6)
    blocked = make_urn(7)
    short = make_urn(8)
    rejected = make_urn(9)
    requested = [make_urn(10), make_urn(11)]
    all_urns = [imported_gone, imported_trashed, pending, ready, attached, failed, blocked, short, rejected, *requested]
    posts = {
        imported_gone: raw_post(imported_gone),
        imported_trashed: raw_post(imported_trashed),
        pending: raw_post(pending, images=("urn:li:image:TakeoverPending",)),
        ready: raw_post(ready),
        attached: raw_post(attached, images=("urn:li:image:TakeoverAttached",)),
        failed: raw_post(failed),
        blocked: raw_post(blocked, images=("urn:li:image:TakeoverBlocked",)),
        short: raw_post(short, commentary="Short reshare", reshare=True),
        rejected: raw_post(rejected),
    }
    saved_org = php("echo json_encode(get_option('pmir_organization', null));")
    saved_author = php("echo json_encode(get_option('pmir_author', null));")
    created_posts, created_attachments = [], []
    temp = Path(tempfile.mkdtemp(dir=REPO / "tests", prefix=".takeover-"))
    try:
        php("update_option('pmir_organization', " + json.dumps(ORG) + "); echo 1;")
        cleanup(all_urns)
        trashed_post = create_wp_post(imported_trashed, "publish")
        created_posts.append(trashed_post)
        php("wp_trash_post(" + str(trashed_post) + "); echo 1;")
        attachment_id = create_wp_attachment(attached, "urn:li:image:TakeoverAttached")
        created_attachments.append(attachment_id)

        queue_path = temp / "queue.sqlite3"
        build_queue(
            queue_path,
            posts=posts,
            imported_posts={imported_gone: 999001, imported_trashed: trashed_post},
            pending_urn=pending,
            ready_urn=ready,
            attached_urn=attached,
            attachment_id=attachment_id,
            failed_urn=failed,
            blocked_urn=blocked,
            short_urn=short,
            rejected_urn=rejected,
            requests=requested,
        )
        # Dry run changes nothing and explains what it would do.
        before = plugin_rows(all_urns)
        out = takeover(queue_path)
        assert out.returncode == 0, out.stderr or out.stdout
        assert "dry run" in out.stdout and "would import" in out.stdout and "Nothing was changed" in out.stdout, (
            out.stdout
        )
        assert plugin_rows(all_urns) == before, "dry run changed the plugin tables"

        # Refusals: wrong schema, processing job, another organisation.
        bad_version = temp / "version4.sqlite3"
        import sqlite3

        db = sqlite3.connect(bad_version)
        db.execute("PRAGMA user_version=4")
        db.commit()
        db.close()
        refused = takeover(bad_version, "apply")
        assert refused.returncode != 0, refused.stderr
        assert error_line(refused) == (
            "Error: Refusing queue schema version 4; this takeover reads only schema version 5."
        )
        processing = temp / "processing.sqlite3"
        from linkedin_mirror.queue import Queue

        q = Queue(processing, ORG)
        q.prepare({"results": {pending: posts[pending]}})
        with q.connect() as database:
            database.execute("UPDATE jobs SET state='processing'")
        refused = takeover(processing, "apply")
        assert refused.returncode != 0, refused.stderr
        assert error_line(refused) == (
            "Error: Refusing queue database: 1 job(s) are in processing. Stop the worker and let it finish first."
        )
        foreign = temp / "foreign.sqlite3"
        q = Queue(foreign, OTHER_ORG)
        q.prepare({"results": {make_urn(90): raw_post(make_urn(90), author=OTHER_ORG)}})
        refused = takeover(foreign, "apply")
        assert refused.returncode != 0, refused.stderr
        assert error_line(refused) == (
            f"Error: Refusing queue database: it contains posts from another organisation "
            f"({OTHER_ORG}), not the configured {ORG}."
        )
        assert plugin_rows(all_urns) == before, "a refused takeover changed the tables"

        # Apply, then check every state came across.
        applied = takeover(queue_path, "apply")
        assert applied.returncode == 0, applied.stderr or applied.stdout
        assert "Imported" in applied.stdout and "would import" not in applied.stdout, applied.stdout
        rows = plugin_rows(all_urns)
        jobs = {row["urn"]: row for row in rows["jobs"]}
        assert set(jobs) == set(posts) - {short, rejected}, jobs.keys()
        assert jobs[imported_gone]["state"] == "imported" and int(jobs[imported_gone]["wp_id"]) == 999001
        assert jobs[imported_trashed]["state"] == "imported" and int(jobs[imported_trashed]["wp_id"]) == trashed_post
        assert jobs[pending]["state"] == "pending" and int(jobs[pending]["links_ready"]) == 1
        assert jobs[ready]["state"] == "pending" and int(jobs[ready]["ready_at"]) > 0
        assert jobs[attached]["state"] == "pending" and int(jobs[attached]["ready_at"]) > 0
        assert jobs[failed]["state"] == "failed" and int(jobs[failed]["attempts"]) == 5, jobs[failed]
        assert "simulated failure" in jobs[failed]["error"], jobs[failed]
        assert jobs[blocked]["state"] == "blocked" and "unavailable" in jobs[blocked]["error"], jobs[blocked]
        images = {(row["post_urn"], int(row["position"])): row for row in rows["images"]}
        assert images[(pending, 1)]["attachment_id"] is None
        assert images[(attached, 1)]["attachment_id"] is not None
        assert int(images[(attached, 1)]["attachment_id"]) == attachment_id
        assert images[(attached, 1)]["url"] is None
        assert int(images[(blocked, 1)]["unavailable"]) == 3
        seen = {row["urn"]: row for row in rows["seen_posts"]}
        assert short in seen and seen[short]["outcome"] == "skipped", seen
        assert rejected in seen and seen[rejected]["outcome"] == "rejected", seen
        assert seen[rejected]["reason"] == "LinkedIn reported status 503", seen
        assert {row["urn"] for row in rows["requests"]} == set(requested), rows["requests"]

        # Running it again is safe and lists the existing records.
        snapshot = plugin_rows(all_urns)
        again = takeover(queue_path, "apply")
        assert again.returncode == 0, again.stderr or again.stdout
        assert "Kept existing plugin records" in again.stdout and "Imported 0 job(s)" in again.stdout, again.stdout
        assert plugin_rows(all_urns) == snapshot, "the second takeover changed the tables"

        # Send every post again through /prepare: nothing is imported twice and
        # the deleted or trashed imports stay as they are.
        response = route_prepare(
            {
                "requested_ids": [urn for urn in posts],
                "response": {
                    "results": posts,
                    "errors": {rejected: {"status": 503}},
                },
            }
        )
        assert response["status"] == 200, response
        data = response["data"]
        assert data["accepted"] == 0, data
        assert data["duplicates"] == 7, data
        assert data["skipped"] == 1, data
        rows = plugin_rows(all_urns)
        jobs_after = {row["urn"]: row for row in rows["jobs"]}
        assert jobs_after[imported_gone]["state"] == "imported", jobs_after[imported_gone]
        assert jobs_after[imported_trashed]["state"] == "imported", jobs_after[imported_trashed]
        assert jobs_after[failed]["state"] == "failed" and jobs_after[blocked]["state"] == "blocked"
        assert (
            php(
                "echo json_encode((int) count(get_posts(['post_status' => 'any', 'numberposts' => -1,"
                " 'meta_key' => '_linkedin_mirror_source', 'meta_value' => " + json.dumps(imported_gone) + "])));"
            )
            == 0
        ), "a deleted imported post came back"
        assert php("echo json_encode(get_post_status(" + str(trashed_post) + "));") == "trash", (
            "a trashed imported post came back"
        )
        print("PASS takeover (every state, refusals, idempotence, /prepare replay)")
    finally:
        try:
            cleanup(all_urns, created_posts, created_attachments)
        finally:
            restore = (
                "foreach (['pmir_organization' => "
                + json.dumps(saved_org)
                + ", 'pmir_author' => "
                + json.dumps(saved_author)
                + "] as $name => $value) {"
            )
            restore += (
                " if ($value === null) { delete_option($name); } else { update_option($name, $value); } } echo 1;"
            )
            php(restore)
            import shutil

            shutil.rmtree(temp, ignore_errors=True)


if __name__ == "__main__":
    main()
