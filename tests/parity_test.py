"""Render synthetic posts with the Python reference and the plugin, and compare.

Set LWM_REFERENCE to a checkout of linkedin-wordpress-mirror (or place one at
reference/). Uses synthetic posts only.
"""

import json
import os
import subprocess
import sys
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent
LAB = REPO / "lab"
REFERENCE = Path(os.environ.get("LWM_REFERENCE") or REPO / "reference")
sys.path.insert(0, str(REFERENCE))

from linkedin_mirror.model import parse_post  # noqa: E402
from linkedin_mirror.render import Attachment, render_post  # noqa: E402

ORG = "urn:li:organization:123456"
STUBS = {
    "https://lnkd.in/demo": ("https://example.org/article?utm_source=li&item=2", "Games & Innovation 2026"),
    "https://lnkd.in/youtube": ("https://www.youtube.com/watch?v=Example0123&t=42", "Video title"),
    "https://lnkd.in/fail": ("https://lnkd.in/fail", "https://lnkd.in/fail"),
}


def raw_post(commentary="A post", images=(), **extra):
    raw = {
        "id": "urn:li:share:1000000000000000001",
        "author": ORG,
        "visibility": "PUBLIC",
        "lifecycleState": "PUBLISHED",
        "publishedAt": 1669550430000,
        "commentary": commentary,
    }
    if len(images) == 1:
        raw["content"] = {"media": {"id": images[0], "altText": "A [photo] & caption"}}
    elif images:
        raw["content"] = {
            "multiImage": {
                "images": [{"id": image, "altText": f"Photo {index} [x] & y"} for index, image in enumerate(images, 1)]
            }
        }
    raw.update(extra)
    return raw


def stub_resolver(url):
    return STUBS.get(url, (url, url))


def python_render(case):
    post = parse_post(case["raw"], ORG)
    if post is None:
        return {"skipped": True}
    attachments = [Attachment(a["urn"], a["id"], a["url"]) for a in case["attachments"]]
    title, content, featured = render_post(
        post, attachments, resolver=stub_resolver, omit_trailing_people=case["omit_trailing_people"]
    )
    return {"title": title, "content": content, "featured": featured}


def cases():
    many = [
        "urn:li:image:ExampleA",
        "urn:li:image:ExampleB",
        "urn:li:image:ExampleC",
    ]
    trailing = (
        "Organized by @[Science & Games](urn:li:organization:123) and @[Alex Example](urn:li:person:friend).\n\n"
        "Welcome!\n\n"
        "@[One Person](urn:li:person:one) @[Another Person](urn:li:person:two)"
    )
    return [
        {
            "name": "short_heading_joined",
            "raw": raw_post("Join us!\nSUBSTITUTE LECTURER IN GAME DESIGN\nhttps://example.org/job"),
            "attachments": [],
            "omit_trailing_people": True,
        },
        {
            "name": "joined_heading_ignores_url",
            "raw": raw_post("Read more\nhttps://example.org/long-news-address"),
            "attachments": [],
            "omit_trailing_people": True,
        },
        {
            "name": "long_title_spaces",
            "raw": raw_post(" ".join(["heading"] * 30)),
            "attachments": [],
            "omit_trailing_people": True,
        },
        {
            "name": "long_title_one_word",
            "raw": raw_post("a" * 150),
            "attachments": [],
            "omit_trailing_people": True,
        },
        {
            "name": "empty_text",
            "raw": raw_post(""),
            "attachments": [],
            "omit_trailing_people": True,
        },
        {
            "name": "whitespace_text_crlf",
            "raw": raw_post(" \r\n\t\r\n "),
            "attachments": [],
            "omit_trailing_people": True,
        },
        {
            "name": "unicode_crlf_paragraphs",
            "raw": raw_post("Svenska & <text>\r\nNext line\r\n\r\n   \r\nNästa stycke åäö 🎮"),
            "attachments": [],
            "omit_trailing_people": True,
        },
        {
            "name": "trailing_people_omitted",
            "raw": raw_post(trailing),
            "attachments": [],
            "omit_trailing_people": True,
        },
        {
            "name": "trailing_people_kept",
            "raw": raw_post(trailing),
            "attachments": [],
            "omit_trailing_people": False,
        },
        {
            "name": "escaped_person_tags_omitted",
            "raw": raw_post(
                "Body with @[Someone](urn:li:person:inside\\_text).\n\n"
                r"@[First Tag](urn:li:person:opaque\_identifier) @[Second Tag](urn:li:person:another-\_) "
            ),
            "attachments": [],
            "omit_trailing_people": True,
        },
        {
            "name": "mentions_and_brackets",
            "raw": raw_post(
                r"Try [gallery] with \#world, @[Org \[X\]](urn:li:organization:99), "
                r"@[Alice](urn:li:person:friend) and {hashtag|\#|GameDev} \(paren\). "
                "https://example.org/[x] https://example.org/a_b?x=1&y=2."
            ),
            "attachments": [],
            "omit_trailing_people": True,
        },
        {
            "name": "linkify_punctuation",
            "raw": raw_post(
                "First https://example.org/wiki/Topic_(game). "
                "Second (https://example.org/page?a=1&b=2)! "
                "Third www.example.org/Path, "
                "not-a-link wordhttps://example.org/nope @https://example.org/at _https://example.org/under "
                "end https://example.org/end?"
            ),
            "attachments": [],
            "omit_trailing_people": True,
        },
        {
            "name": "stubbed_links_and_labels",
            "raw": raw_post(
                "Read more: https://lnkd.in/demo. "
                "Failed: https://lnkd.in/fail. "
                "Direct: https://example.org/direct?a=1&b=2."
            ),
            "attachments": [],
            "omit_trailing_people": True,
        },
        {
            "name": "youtube_embeds",
            "raw": raw_post(
                "Watch the talk: https://youtu.be/Example0123?t=42\r\n\r\n"
                "https://www.youtube.com/watch?v=Example0456&feature=youtu.be\r\n\r\n"
                "See https://lnkd.in/youtube to learn more. "
                "Short https://www.youtube.com/shorts/Example0789 and "
                "invalid https://youtube.com/watch?v=invalid"
            ),
            "attachments": [],
            "omit_trailing_people": True,
        },
        {
            "name": "one_image",
            "raw": raw_post("One image.\n\nSecond paragraph.", images=("urn:li:image:ExampleA",)),
            "attachments": [
                {"urn": "urn:li:image:ExampleA", "id": 42, "url": "https://example.org/a[gallery].jpg?x=1&y=2"}
            ],
            "omit_trailing_people": True,
        },
        {
            "name": "several_images",
            "raw": raw_post("Several images.", images=tuple(many)),
            "attachments": [
                {"urn": many[0], "id": 50, "url": "https://example.org/a.jpg?x=1&y=2"},
                {"urn": many[1], "id": 51, "url": "https://example.org/b[1].png"},
                {"urn": many[2], "id": 52, "url": "https://example.org/c.webp"},
            ],
            "omit_trailing_people": True,
        },
    ]


def compose(*args, input_text=None):
    return subprocess.run(
        ["docker", "compose", *args], cwd=LAB, text=True, capture_output=True, input=input_text, check=False
    )


def main():
    all_cases = cases()
    for case in all_cases:
        case["organization"] = ORG
        case["stubs"] = STUBS
    expected = {case["name"]: python_render(case) for case in all_cases}
    reply = compose(
        "run",
        "--rm",
        "-T",
        "cli",
        "wp",
        "eval-file",
        "/tests/render_post_cli.php",
        input_text=json.dumps({"cases": all_cases}),
    )
    if reply.returncode != 0:
        raise SystemExit(reply.stderr or reply.stdout)
    got = json.loads(reply.stdout)
    failed = []
    for case in all_cases:
        name = case["name"]
        if got.get(name) != expected[name]:
            failed.append((name, expected[name], got.get(name)))
    if failed:
        for name, want, have in failed:
            print(
                f"FAIL {name}\n"
                f"want: {json.dumps(want, ensure_ascii=False)}\n"
                f"got:  {json.dumps(have, ensure_ascii=False)}"
            )
        raise SystemExit(1)
    print(f"PASS parity ({len(all_cases)} cases: {', '.join(c['name'] for c in all_cases)})")


if __name__ == "__main__":
    main()
