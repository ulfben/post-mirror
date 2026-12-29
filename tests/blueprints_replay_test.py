"""Replay the Make recovery and fetch scenarios against the plugin's REST routes."""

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
        content = {"multiImage": {"images": [{"id": image} for image in images]}}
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


def supply_images(image_batches):
    supplied = 0
    for batch in image_batches:
        image_urns = ids_from_query(batch["ids_query"])
        assert image_urns, batch
        link = "https://fake.licdn.com/replay/" + image_urns[0][-6:]
        linkedin_body = {
            "results": {
                image_urn: {
                    "id": image_urn,
                    "status": "AVAILABLE",
                    "downloadUrl": link + "?sig=replay",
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


def wait_for_state(urn, states, limit=30):
    started = time.time()
    while time.time() - started < limit:
        state = php(
            "global $wpdb; echo json_encode($wpdb->get_var("
            "$wpdb->prepare('SELECT state FROM ' . pmir_table('jobs') . ' WHERE urn = %s', " + json.dumps(urn) + ")));"
        )
        if state in states:
            return state
        time.sleep(1)
    raise AssertionError(f"{urn} did not reach {states}; last state {state}")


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


def replay_recovery():
    post_urn = f"{PREFIX}0101"
    image_urn = "urn:li:image:ReplayImage001"
    status, first = call(
        "prepare",
        {"requested_ids": [post_urn], "response": {"results": {post_urn: raw_post(post_urn, (image_urn,))}}},
    )
    assert status == 200 and first["accepted"] == 1, first
    assert first["image_batches"], first

    # Recovery module 1: ask for pending image downloads.
    status, reply = call("prepare", {"results": {}})
    assert status == 200, reply
    batches = reply["image_batches"]
    assert batches, reply
    assert any(image_urn in ids_from_query(batch["ids_query"]) for batch in batches), batches

    # Recovery modules 2-5: iterate batches, get LinkedIn image URLs, stringify and POST /images.
    supplied = supply_images(batches)
    assert supplied >= 1, supplied
    assert wait_for_state(post_urn, {"imported"}) == "imported"
    status, empty = call("prepare", {"results": {}})
    assert not empty["image_batches"], empty
    row = php(
        "global $wpdb; echo json_encode($wpdb->get_row($wpdb->prepare("
        '"SELECT a.ID, a.post_status, m.meta_value AS source '
        "FROM {$wpdb->posts} a JOIN {$wpdb->postmeta} m ON m.post_id = a.ID "
        "AND m.meta_key = '_linkedin_mirror_source' WHERE m.meta_value = %s\", "
        + json.dumps(post_urn)
        + "), ARRAY_A));"
    )
    assert row and row["post_status"] == "pending" and row["source"] == post_urn, row
    print("PASS replay recovery (image_batches -> LinkedIn -> /images -> imported)")


def replay_fetch():
    post_urn = f"{PREFIX}0201"
    image_urn = "urn:li:image:ReplayImage002"
    requested = php(
        "update_option('pmir_test_no_loopback', 1, false); echo json_encode(pmir_request_post("
        + json.dumps(post_urn)
        + "));"
    )
    assert requested is True, requested

    # Fetch module 1: ask for requested posts.
    status, found = call("prepare", {"results": {}})
    assert status == 200 and found["post_batches"], found
    batch = found["post_batches"][0]
    assert batch["ids"] == [post_urn], batch
    assert batch["ids_query"] == "List(" + urllib.parse.quote(post_urn, safe="") + ")", batch

    # Fetch modules 2-5: iterate post batches and get the full posts from LinkedIn.
    post_urns = batch["ids"]
    linkedin_response = {
        "results": {urn: raw_post(urn, (image_urn,)) for urn in post_urns},
        "statuses": {},
        "errors": {},
    }
    ids_json = json.dumps(batch["ids"])
    response_json = json.dumps(linkedin_response)

    # Fetch module 6: serialize both and POST /prepare.
    prepared = json.loads('{"requested_ids":' + ids_json + ',"response":' + response_json + "}")
    status, queued = call("prepare", prepared)
    assert status == 200 and queued["accepted"] == 1, queued
    assert not queued["post_batches"], queued
    assert queued["image_batches"], queued

    # Fetch modules 7-10: supply the image download URLs.
    supplied = supply_images(queued["image_batches"])
    assert supplied >= 1, supplied
    assert wait_for_state(post_urn, {"imported"}) == "imported"
    assert php("global $wpdb; echo json_encode(pmir_is_requested(" + json.dumps(post_urn) + "));") is False
    row = php(
        "global $wpdb; echo json_encode($wpdb->get_row($wpdb->prepare("
        '"SELECT a.ID, a.post_status, c.meta_value AS complete '
        "FROM {$wpdb->posts} a JOIN {$wpdb->postmeta} m ON m.post_id = a.ID "
        "AND m.meta_key = '_linkedin_mirror_source' AND m.meta_value = %s "
        "JOIN {$wpdb->postmeta} c ON c.post_id = a.ID AND c.meta_key = '_linkedin_mirror_complete'\", "
        + json.dumps(post_urn)
        + "), ARRAY_A));"
    )
    assert row and row["post_status"] == "pending" and row["complete"] == "1", row
    print("PASS replay fetch (post_batches -> LinkedIn -> /prepare -> images -> imported)")


def main():
    saved = php("echo json_encode(get_option('pmir_test_no_loopback', null));")
    cleanup()
    try:
        replay_recovery()
        replay_fetch()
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
