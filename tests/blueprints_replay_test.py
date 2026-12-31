"""Replay the Make recovery scenario against the plugin's REST routes."""

import json
import os
import subprocess
import time
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

LAB = Path(__file__).resolve().parent.parent / "lab"
ENV = dict(line.split("=", 1) for line in (LAB / ".env").read_text().split())
BASE = os.environ.get("PUBLIC_BASE") or f"http://{ENV['SITE_HOST']}:{ENV['LAB_PORT']}"
API = f"{BASE}/wp-json/post-mirror/v1"
ORG = "urn:li:organization:123456"
PREFIX = "urn:li:share:773"


def compose(*args):
    return subprocess.run(
        ["docker", "compose", *args],
        cwd=LAB,
        text=True,
        capture_output=True,
        check=False,
    )


def php(code):
    result = compose("run", "--rm", "-T", "cli", "wp", "eval", code)
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    return json.loads(result.stdout.strip().splitlines()[-1])


def call(path, body=None):
    request = urllib.request.Request(
        f"{API}/{path}",
        headers={
            "Authorization": "Bearer " + ENV["MIRROR_TOKEN"],
            "Content-Type": "application/json",
            "User-Agent": "post-mirror-blueprint-replay",
        },
        data=None if body is None else json.dumps(body).encode(),
    )
    try:
        with urllib.request.urlopen(request, timeout=60) as response:
            return response.status, json.load(response)
    except urllib.error.HTTPError as error:
        return error.code, json.load(error)


def raw_post(urn, images=()):
    content = {}
    if len(images) == 1:
        content = {"media": {"id": images[0], "altText": "Replay image"}}
    elif images:
        content = {"multiImage": {"images": [{"id": image, "altText": "Replay image"} for image in images]}}
    return {
        "id": urn,
        "author": ORG,
        "visibility": "PUBLIC",
        "lifecycleState": "PUBLISHED",
        "publishedAt": 1700000000000,
        "commentary": "Synthetic replay post\n\nBody.",
        "content": content,
    }


def ids_from_query(ids_query):
    assert ids_query.startswith("List(") and ids_query.endswith(")"), ids_query
    return [urllib.parse.unquote(item) for item in ids_query[5:-1].split(",") if item]


def request_source(urn):
    return php("echo json_encode(pmir_request_source(" + json.dumps(urn) + "));")


def supply_images(image_batches):
    supplied = 0
    for batch in image_batches:
        image_urns = ids_from_query(batch["ids_query"])
        assert image_urns, batch
        linkedin_body = {
            "results": {
                image_urn: {
                    "id": image_urn,
                    "status": "AVAILABLE",
                    "downloadUrl": "https://fake.licdn.com/replay/" + image_urn[-6:] + "?sig=replay",
                    "downloadUrlExpiresAt": int((time.time() + 3600) * 1000),
                }
                for image_urn in image_urns
            }
        }
        # Make serializes the LinkedIn response with TransformToJSON, then sends
        # that JSON string as the HTTP body with inputMethod jsonString.
        body = json.loads(json.dumps(linkedin_body))
        status, response = call("images", body)
        assert status == 200, response
        assert response["unavailable_images"] == 0, response
        supplied += response["supplied_references"]
    return supplied


def finish_import(urn):
    """Run the worker rounds WP-Cron would ask for until the post is imported."""
    state = php(
        "global $wpdb; $urn = "
        + json.dumps(urn)
        + "; "
        + "$state = null; "
        + "$sql = 'SELECT state FROM ' . pmir_table('jobs') . ' WHERE urn = %s'; "
        + "for ($i = 0; $i < 8; $i++) { "
        + "$state = $wpdb->get_var($wpdb->prepare($sql, $urn)); "
        + "if ($state === 'imported' || $state === null) { break; } "
        + "pmir_work(); "
        + "} "
        + "$state = $wpdb->get_var($wpdb->prepare($sql, $urn)); "
        + "echo json_encode($state);"
    )
    assert state == "imported", (urn, state)
    return state


def cleanup():
    php(
        """
global $wpdb;
$prefix = 'urn:li:share:773%';
foreach (['jobs' => 'urn', 'images' => 'post_urn', 'links' => 'post_urn',
          'seen_posts' => 'urn', 'requests' => 'urn'] as $name => $column) {
    $table = pmir_table($name);
    $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE $column LIKE %s", $prefix));
}
$ids = $wpdb->get_col($wpdb->prepare(
    "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_linkedin_mirror_source' AND meta_value LIKE %s", $prefix
));
foreach (array_unique($ids) as $id) {
    wp_delete_post((int) $id, true);
}
$attachments = $wpdb->get_col($wpdb->prepare(
    "SELECT post_id FROM {$wpdb->postmeta}
     WHERE meta_key = '_linkedin_mirror_post_source' AND meta_value LIKE %s", $prefix
));
foreach (array_unique($attachments) as $id) {
    wp_delete_attachment((int) $id, true);
}
echo json_encode(['ok' => true]);
"""
    )


def run_post_route(batch, images_by_urn):
    """Modules 3-7: LinkedIn posts, two serializers, then POST /prepare."""
    response = {
        "results": {urn: raw_post(urn, images_by_urn.get(urn, ())) for urn in batch["ids"]},
        "statuses": {},
        "errors": {},
    }
    return call("prepare", {"requested_ids": batch["ids"], "response": response})


def replay_empty_night():
    status, reply = call("prepare", {"results": {}})
    assert status == 200, reply
    assert reply["post_batches"] == [] and reply["image_batches"] == [], reply
    print("PASS replay empty night (root Prepare only; 1 operation)")


def replay_requested_post_two_images():
    post_urn = f"{PREFIX}0101"
    image_urns = ["urn:li:image:ReplayImage001", "urn:li:image:ReplayImage002"]
    assert php("echo json_encode(pmir_request_post(" + json.dumps(post_urn) + "));") is True

    # Root Prepare (module 1) returns one post batch and no image batch yet.
    status, first = call("prepare", {"results": {}})
    assert status == 200 and len(first["post_batches"]) == 1, first
    assert first["post_batches"][0]["ids"] == [post_urn], first
    assert first["image_batches"] == [], first

    # Route 1 (modules 3-7) fetches the post and queues its images.
    status, queued = run_post_route(first["post_batches"][0], {post_urn: image_urns})
    assert status == 200 and queued["accepted"] == 1, queued
    assert queued["post_batches"] == [], queued
    assert len(queued["image_batches"]) == 1, queued
    assert sorted(ids_from_query(queued["image_batches"][0]["ids_query"])) == sorted(image_urns), queued

    # Route 2 (modules 8-12) asks Prepare again and supplies both images in one batch.
    status, second = call("prepare", {"results": {}})
    assert status == 200 and len(second["image_batches"]) == 1, second
    assert sorted(ids_from_query(second["image_batches"][0]["ids_query"])) == sorted(image_urns), second
    supplied = supply_images(second["image_batches"])
    assert supplied == 2, supplied
    assert finish_import(post_urn) == "imported"
    assert request_source(post_urn) is None
    print("PASS replay requested post (2 images in 1 batch; 11 operations)")


def replay_transient_batch():
    good_urn = f"{PREFIX}0201"
    retry_urn = f"{PREFIX}0202"
    rate_limited_urn = f"{PREFIX}0203"
    status, acquired = call(
        "prepare",
        {
            "requested_ids": [good_urn, retry_urn, rate_limited_urn],
            "response": {
                "results": {good_urn: raw_post(good_urn)},
                "errors": {
                    retry_urn: {"status": 503},
                    rate_limited_urn: {"status": 429},
                },
            },
        },
    )
    assert status == 200 and acquired["accepted"] == 1, acquired
    assert request_source(retry_urn) == "automatic", request_source(retry_urn)
    assert request_source(rate_limited_urn) == "automatic", request_source(rate_limited_urn)
    assert sorted(ids_from_query(acquired["post_batches"][0]["ids_query"])) == sorted([retry_urn, rate_limited_urn])

    # The next recovery run fetches both again and supplies their images.
    status, first = call("prepare", {"results": {}})
    assert status == 200 and len(first["post_batches"]) == 1, first
    batch = first["post_batches"][0]
    assert sorted(batch["ids"]) == sorted([retry_urn, rate_limited_urn]), batch
    images = {
        retry_urn: ("urn:li:image:ReplayImage003",),
        rate_limited_urn: ("urn:li:image:ReplayImage004",),
    }
    status, queued = run_post_route(batch, images)
    assert status == 200 and queued["accepted"] == 2, queued
    assert len(queued["image_batches"]) == 1, queued
    status, second = call("prepare", {"results": {}})
    assert status == 200 and second["image_batches"], second
    assert supply_images(second["image_batches"]) == 2
    for urn in (retry_urn, rate_limited_urn, good_urn):
        assert finish_import(urn) == "imported"
        assert request_source(urn) is None
    print("PASS replay transient batch (503 and 429 retried and imported)")


def replay_image_only():
    post_urn = f"{PREFIX}0301"
    image_urn = "urn:li:image:ReplayImage005"
    status, queued = call(
        "prepare",
        {"requested_ids": [post_urn], "response": {"results": {post_urn: raw_post(post_urn, (image_urn,))}}},
    )
    assert status == 200 and queued["accepted"] == 1, queued
    assert queued["image_batches"], queued

    # No posts are requested; route 1 stops and route 2 refreshes the image URL.
    status, first = call("prepare", {"results": {}})
    assert status == 200 and first["post_batches"] == [] and first["image_batches"], first
    status, second = call("prepare", {"results": {}})
    assert status == 200 and second["image_batches"], second
    assert supply_images(second["image_batches"]) == 1
    assert finish_import(post_urn) == "imported"
    print("PASS replay image-only recovery (post route skipped; image route runs)")


def replay_post_error_does_not_stop_images():
    pending_post = f"{PREFIX}0401"
    image_urn = "urn:li:image:ReplayImage006"
    requested_post = f"{PREFIX}0402"
    status, queued = call(
        "prepare",
        {
            "requested_ids": [pending_post],
            "response": {"results": {pending_post: raw_post(pending_post, (image_urn,))}},
        },
    )
    assert status == 200 and queued["accepted"] == 1 and queued["image_batches"], queued
    assert php("echo json_encode(pmir_request_post(" + json.dumps(requested_post) + "));") is True

    status, first = call("prepare", {"results": {}})
    assert status == 200 and len(first["post_batches"]) == 1 and len(first["image_batches"]) == 1, first
    assert first["post_batches"][0]["ids"] == [requested_post], first

    # Route 1's LinkedIn call fails and its Ignore handlers swallow the error.
    # Route 2 still runs: it asks Prepare again and supplies the pending image.
    status, second = call("prepare", {"results": {}})
    assert status == 200 and second["image_batches"], second
    assert supply_images(second["image_batches"]) == 1
    assert finish_import(pending_post) == "imported"
    assert request_source(requested_post) == "person"
    status, next_run = call("prepare", {"results": {}})
    assert status == 200 and next_run["post_batches"][0]["ids"] == [requested_post], next_run
    print("PASS replay post error isolation (route 1 fails; route 2 still supplies images)")


def main():
    saved = php("echo json_encode(get_option('pmir_test_no_loopback', null));")
    cleanup()
    try:
        php("update_option('pmir_test_no_loopback', 1, false); echo json_encode(true);")
        replay_empty_night()
        replay_requested_post_two_images()
        cleanup()
        replay_transient_batch()
        cleanup()
        replay_image_only()
        cleanup()
        replay_post_error_does_not_stop_images()
    finally:
        cleanup()
        php(
            "if ("
            + json.dumps(saved)
            + " === null) { delete_option('pmir_test_no_loopback'); } else { update_option('pmir_test_no_loopback', "
            + json.dumps(saved)
            + ", false); } echo json_encode(true);"
        )


if __name__ == "__main__":
    main()
