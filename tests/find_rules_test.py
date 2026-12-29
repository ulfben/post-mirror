"""Compare the plugin's post and media lookup with the reference rules.

Uses synthetic posts in the lab WordPress and the reference's wordpress.php.
"""

import json
import os
import subprocess
import time
from pathlib import Path
from urllib.parse import quote

REPO = Path(__file__).resolve().parent.parent
LAB = REPO / "lab"
REFERENCE = Path(os.environ.get("LWM_REFERENCE") or REPO / "reference")
ORG = "urn:li:organization:123456"
MARKER = "--PMIR-JSON--"


def compose(*args, input_text=None):
    return subprocess.run(
        ["docker", "compose", *args],
        cwd=LAB,
        text=True,
        input=input_text,
        capture_output=True,
        check=False,
    )


def php(code):
    result = compose("run", "--rm", "-T", "cli", "wp", "--path=/var/www/html", "eval", code)
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    return json.loads(result.stdout.strip().splitlines()[-1])


def reference_call(payload):
    result = compose(
        "run",
        "--rm",
        "-T",
        "-v",
        f"{REFERENCE}:/reference:ro",
        "cli",
        "wp",
        "--path=/var/www/html",
        "eval-file",
        "/reference/linkedin_mirror/wordpress.php",
        input_text=json.dumps(payload),
    )
    return result


def plugin_call(payload):
    return compose(
        "run",
        "--rm",
        "-T",
        "cli",
        "wp",
        "--path=/var/www/html",
        "eval-file",
        "/tests/wordpress_rules_cli.php",
        input_text=json.dumps(payload),
    )


def parse_reference(result):
    if result.returncode != 0:
        return None, result.stderr
    return json.loads(result.stdout.rsplit("--LINKEDIN-MIRROR-JSON--", 1)[1]), ""


def parse_plugin(result):
    if result.returncode != 0:
        return None, result.stderr
    return json.loads(result.stdout.rsplit(MARKER, 1)[1]), ""


def error_text(result):
    lines = [line.strip() for line in result.stderr.splitlines() if line.strip()]
    lines = [line for line in lines if not line.startswith("Container ")]
    if lines and lines[0].startswith("Error: "):
        lines[0] = lines[0][len("Error: ") :]
    return lines[0] if lines else ""


def compare(payload):
    reference = reference_call(payload)
    plugin = plugin_call(payload)
    if reference.returncode != 0 or plugin.returncode != 0:
        assert reference.returncode != 0 and plugin.returncode != 0, (
            payload,
            error_text(reference),
            error_text(plugin),
            plugin.stdout,
        )
        want_error, got_error = error_text(reference), error_text(plugin)
        assert got_error == want_error, f"{payload}: reference error {want_error!r}, plugin {got_error!r}"
        return None, None
    want = json.loads(reference.stdout.rsplit("--LINKEDIN-MIRROR-JSON--", 1)[1])
    got = json.loads(plugin.stdout.rsplit(MARKER, 1)[1])
    assert got == want, f"{payload}: reference {want!r}, plugin {got!r}"
    return want, got


def slug(urn):
    return urn.lower().replace("urn:li:", "linkedin-", 1).replace(":", "-")


def pending_slug(urn):
    import hashlib

    return "linkedin-mirror-pending-" + hashlib.sha256(urn.encode()).hexdigest()[:20]


def create_post(content, *, status="draft", title="Integration post", name="", meta=None):
    meta = meta or {}
    code = (
        "$data = ["
        "'post_type' => 'post',"
        f"'post_status' => {json.dumps(status)},"
        f"'post_title' => {json.dumps(title)},"
        f"'post_content' => {json.dumps(content)},"
        f"'post_name' => {json.dumps(name)},"
        f"'meta_input' => json_decode({json.dumps(json.dumps(meta))}, true),"
        "];"
        "$id = wp_insert_post(wp_slash($data), true);"
        "if (is_wp_error($id)) { throw new RuntimeException($id->get_error_message()); }"
        "echo json_encode((int) $id);"
    )
    return int(php(code))


def attribution_block(urn, encoded=False):
    url = f"https://www.linkedin.com/feed/update/{urn}/"
    if encoded:
        url = f"https://www.linkedin.com/feed/update/{quote(urn, safe='')}/"
    return (
        '<!-- wp:paragraph --><p><em><a href="'
        + url
        + '">Originally posted on LinkedIn</a></em></p><!-- /wp:paragraph -->'
    )


def paragraph(text):
    return f"<!-- wp:paragraph --><p>{text}</p><!-- /wp:paragraph -->"


def make_attachment(post_urn, image_urn, *, title="An attachment"):
    code = (
        "$upload = wp_upload_bits('pmir-find-' . uniqid() . '.png', null, base64_decode("
        + json.dumps("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=")
        + "));"
        "if (!empty($upload['error'])) { throw new RuntimeException($upload['error']); }"
        "$id = wp_insert_attachment(["
        "  'post_mime_type' => 'image/png',"
        "  'post_title' => " + json.dumps(title) + ","
        "  'post_status' => 'inherit',"
        "], $upload['file']);"
        "update_post_meta($id, '_linkedin_mirror_image_source', " + json.dumps(image_urn) + ");"
        "update_post_meta($id, '_linkedin_mirror_post_source', " + json.dumps(post_urn) + ");"
        "echo json_encode((int) $id);"
    )
    return int(php(code))


CREATED_POSTS: list[int] = []
CREATED_ATTACHMENTS: list[int] = []


def cleanup():
    ids = json.dumps(CREATED_POSTS + CREATED_ATTACHMENTS)
    if ids == "[]":
        return
    php(
        "$ids = json_decode(" + json.dumps(ids) + ", true);"
        "foreach ($ids as $id) {"
        "  if (get_post_type($id) === 'attachment') { wp_delete_attachment($id, true); }"
        "  else { wp_delete_post($id, true); }"
        "}"
        "echo 1;"
    )


def admin_id():
    return int(
        php("$u = get_users(['role' => 'administrator', 'number' => 1]); echo json_encode($u ? (int) $u[0]->ID : 0);")
    )


def post_fields(post_id):
    return php(
        "$p = get_post(" + str(int(post_id)) + ");"
        "$cats = wp_get_post_terms($p->ID, 'category', ['fields' => 'names']);"
        "$tags = wp_get_post_terms($p->ID, 'post_tag', ['fields' => 'names']);"
        "echo json_encode(["
        "'status' => $p->post_status, 'name' => $p->post_name, 'title' => $p->post_title,"
        "'content' => $p->post_content, 'date_gmt' => $p->post_date_gmt, 'author' => (int) $p->post_author,"
        "'source' => get_post_meta($p->ID, '_linkedin_mirror_source', true),"
        "'complete' => get_post_meta($p->ID, '_linkedin_mirror_complete', true),"
        "'modified_set' => $p->post_modified_gmt !== $p->post_date_gmt,"
        "'modified_matches_gmt' => $p->post_modified === get_date_from_gmt($p->post_modified_gmt),"
        "'thumb' => (int) get_post_thumbnail_id($p->ID),"
        "'categories' => is_wp_error($cats) ? [] : $cats, 'tags' => is_wp_error($tags) ? [] : $tags"
        "]);"
    )


def draft_request(urn, *, title="Draft title", content="<!-- wp:paragraph --><p>Body.</p><!-- /wp:paragraph -->"):
    return {
        "action": "create_draft",
        "urn": urn,
        "slug": slug(urn),
        "title": title,
        "content": content,
        "date_gmt": "2021-02-03 04:05:06",
        "featured_id": 0,
        "author": admin_id(),
        "category": 0,
        "tag": 0,
    }


def create_with(which, request):
    result = reference_call(request) if which == "reference" else plugin_call(request)
    if result.returncode != 0:
        raise AssertionError(error_text(result))
    marker = "--LINKEDIN-MIRROR-JSON--" if which == "reference" else MARKER
    return json.loads(result.stdout.rsplit(marker, 1)[1])["id"]


def finish_draft(post_id, urn, *, status="pending"):
    php(
        "$done = wp_update_post(wp_slash(['ID' => "
        + str(int(post_id))
        + ", 'post_status' => "
        + json.dumps(status)
        + ", 'post_name' => '', 'meta_input' => ['_linkedin_mirror_complete' => '1']]), true);"
        "echo json_encode((int) $done);"
    )


def main():
    base = int(time.time_ns() // 1000)

    def urn_for(number):
        return f"urn:li:share:{base}{number:03d}"

    try:
        # Post lookup: no match at all.
        compare({"action": "find_post", "urn": urn_for(1), "slug": slug(urn_for(1))})

        # A finished current import found by source metadata.
        urn = urn_for(2)
        CREATED_POSTS.append(
            create_post(
                paragraph("A post."),
                status="pending",
                meta={"_linkedin_mirror_source": urn, "_linkedin_mirror_complete": "1"},
            )
        )
        compare({"action": "find_post", "urn": urn, "slug": slug(urn)})

        # A legacy import found only by its deterministic slug is finished.
        urn = urn_for(3)
        CREATED_POSTS.append(create_post(paragraph("Old import."), status="draft", name=slug(urn)))
        compare({"action": "find_post", "urn": urn, "slug": slug(urn)})

        # A legacy import found by the attribution paragraph at the end.
        urn = urn_for(4)
        content = paragraph("Post text.") + "\n\n" + attribution_block(urn)
        CREATED_POSTS.append(create_post(content, status="publish", title="Attribution import"))
        compare({"action": "find_post", "urn": urn, "slug": slug(urn)})

        # Older imports placed the attribution before their media.
        urn = urn_for(5)
        content = (
            paragraph("Post text.")
            + "\n\n"
            + attribution_block(urn, encoded=True)
            + "\n\n"
            + '<!-- wp:image {"id":1} --><figure class="wp-block-image">'
            + '<img src="https://example.org/a.jpg" alt=""/></figure><!-- /wp:image -->'
        )
        CREATED_POSTS.append(create_post(content, status="draft"))
        compare({"action": "find_post", "urn": urn, "slug": slug(urn)})

        # A link to the post elsewhere in an article is not an import marker.
        urn = urn_for(6)
        content = (
            paragraph(f'Read <a href="https://www.linkedin.com/feed/update/{urn}/">this update</a>.')
            + "\n\n"
            + paragraph("An unrelated post.")
        )
        CREATED_POSTS.append(create_post(content, status="publish"))
        compare({"action": "find_post", "urn": urn, "slug": slug(urn)})

        # A draft with the placeholder slug and source metadata is unfinished.
        urn = urn_for(7)
        CREATED_POSTS.append(
            create_post(
                paragraph("Interrupted."),
                status="draft",
                name=pending_slug(urn),
                meta={"_linkedin_mirror_source": urn},
            )
        )
        compare({"action": "find_post", "urn": urn, "slug": slug(urn)})

        # Source metadata without a completion mark is unfinished too.
        urn = urn_for(8)
        CREATED_POSTS.append(
            create_post(paragraph("Metadata only."), status="draft", meta={"_linkedin_mirror_source": urn})
        )
        compare({"action": "find_post", "urn": urn, "slug": slug(urn)})

        # A draft found only by attribution has no proof and stays finished.
        urn = urn_for(9)
        CREATED_POSTS.append(create_post(attribution_block(urn), status="draft"))
        compare({"action": "find_post", "urn": urn, "slug": slug(urn)})

        # Trash and auto-draft are ignored, and the test- slug guard stays.
        urn = urn_for(10)
        CREATED_POSTS.append(create_post(paragraph("Trashed."), status="trash", name=slug(urn)))
        compare({"action": "find_post", "urn": urn, "slug": slug(urn)})

        urn = urn_for(11)
        CREATED_POSTS.append(create_post(paragraph("Test slug."), status="publish", name="test-" + slug(urn)))
        compare({"action": "find_post", "urn": urn, "slug": slug(urn)})

        # Two matches stop both versions with the same clear error.
        urn = urn_for(12)
        for title in ("First copy", "Second copy"):
            CREATED_POSTS.append(
                create_post(
                    paragraph(title),
                    status="publish",
                    meta={"_linkedin_mirror_source": urn, "_linkedin_mirror_complete": "1"},
                )
            )
        compare({"action": "find_post", "urn": urn, "slug": slug(urn)})

        # Media lookup uses both metadata keys and rejects duplicates or broken files.
        urn = urn_for(13)
        image_urn = f"urn:li:image:Find{base}"
        compare({"action": "find_image", "post_urn": urn, "image_urn": image_urn})

        attachment_id = make_attachment(urn, image_urn)
        CREATED_ATTACHMENTS.append(attachment_id)
        compare({"action": "find_image", "post_urn": urn, "image_urn": image_urn})

        # Renaming the title does not hide it.
        php("wp_update_post(['ID' => " + str(attachment_id) + ", 'post_title' => 'Renamed']); echo 1;")
        compare({"action": "find_image", "post_urn": urn, "image_urn": image_urn})

        # A second attachment with the same identity is refused.
        duplicate_id = make_attachment(urn, image_urn)
        CREATED_ATTACHMENTS.append(duplicate_id)
        compare({"action": "find_image", "post_urn": urn, "image_urn": image_urn})

        # One broken file is also refused once the duplicate is gone.
        php(f"wp_delete_attachment({duplicate_id}, true); echo 1;")
        CREATED_ATTACHMENTS.remove(duplicate_id)
        php(f"$f = get_attached_file({attachment_id}); unlink($f); echo 1;")
        compare({"action": "find_image", "post_urn": urn, "image_urn": image_urn})

        # Creating a draft gives both versions the same post: Pending Review,
        # cleared slug, completion mark, and a later modification date.
        ref_urn, plugin_urn = urn_for(20), urn_for(21)
        ref_id = create_with("reference", draft_request(ref_urn))
        CREATED_POSTS.append(ref_id)
        plugin_id = create_with("plugin", draft_request(plugin_urn))
        CREATED_POSTS.append(plugin_id)
        want, got = post_fields(ref_id), post_fields(plugin_id)
        for fields in (want, got):
            fields["source"] = "<urn>"
        assert got == want, f"draft creation: reference {want!r}, plugin {got!r}"
        assert got["status"] == "pending" and got["name"] == "" and got["complete"] == "1", got
        assert got["modified_set"] and got["modified_matches_gmt"] and got["source"] == "<urn>", got

        # The plugin recognises a post the reference created and does not duplicate it.
        again = create_with("plugin", draft_request(ref_urn))
        assert again == ref_id, (again, ref_id)
        assert (
            php(
                "echo json_encode((int) count(get_posts(['post_status' => 'any', 'numberposts' => -1, "
                "'meta_key' => '_linkedin_mirror_source', 'meta_value' => " + json.dumps(ref_urn) + "])));"
            )
            == 1
        )

        # An unfinished draft is completed in place rather than duplicated.
        interrupted_urn = urn_for(22)
        interrupted = create_post(
            paragraph("Interrupted."),
            status="draft",
            name=pending_slug(interrupted_urn),
            meta={"_linkedin_mirror_source": interrupted_urn},
        )
        CREATED_POSTS.append(interrupted)
        completed = create_with("plugin", draft_request(interrupted_urn))
        assert completed == interrupted, (completed, interrupted)
        fields = post_fields(interrupted)
        assert fields["status"] == "pending" and fields["name"] == "" and fields["complete"] == "1", fields

        # A missing category or tag is refused with a reason in both versions.
        missing = draft_request(urn_for(23))
        missing["category"] = 999999
        ref_result = reference_call(missing)
        plugin_result = plugin_call(missing)
        assert ref_result.returncode != 0 and plugin_result.returncode != 0
        assert "category" in error_text(plugin_result).lower(), error_text(plugin_result)

        print("PASS find rules (post, media and draft parity with the reference)")
    finally:
        cleanup()


if __name__ == "__main__":
    main()
