"""Compare /prepare validation and state with Python's parse_batch() and Queue.prepare()."""

import base64
import json
import os
import subprocess
import sys
import tempfile
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent
LAB = REPO / "lab"
REFERENCE = Path(os.environ.get("LWM_REFERENCE") or REPO / "reference")
ORG = "urn:li:organization:123456"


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


def run_plugin(cases):
    payload = base64.b64encode(json.dumps(cases).encode()).decode()
    result = compose(
        "run",
        "--rm",
        "-T",
        "-e",
        "PMIR_PREPARE_CASES=" + payload,
        "cli",
        "wp",
        "--path=/var/www/html",
        "eval-file",
        "/tests/prepare_cli.php",
    )
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    return json.loads(result.stdout.strip().splitlines()[-1])


def raw_post(urn, *, images=(), commentary="Synthetic post", author=ORG, **extra):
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
    post.update(extra)
    return post


def body(value):
    return json.dumps(value)


def build_cases():
    base = "urn:li:share:770000"
    cases = []

    def add(name, steps, seed=()):
        cases.append(
            {
                "name": name,
                "seed_requests": [list(item) for item in seed],
                "steps": [{"body": body(step)} for step in steps],
            }
        )

    u1 = base + "001"
    add(
        "minimal_valid",
        [
            {
                "requested_ids": [u1],
                "response": {"results": {u1: raw_post(u1)}},
            }
        ],
    )

    u2a, u2b, u2c = base + "011", base + "012", base + "013"
    add(
        "mixed_batch",
        [
            {
                "requested_ids": [u2a, u2b, u2c],
                "response": {
                    "results": {
                        u2a: raw_post(u2a, images=("urn:li:image:7702A-1", "urn:li:image:7702A-2")),
                        u2b: raw_post(u2b, author="urn:li:organization:9"),
                        u2c: raw_post(u2c, visibility="LOGGED_IN"),
                    },
                    "statuses": {},
                    "errors": {},
                },
            }
        ],
    )

    u3 = base + "021"
    add(
        "duplicate_steps",
        [
            {"requested_ids": [u3], "response": {"results": {u3: raw_post(u3)}}},
            {"requested_ids": [u3], "response": {"results": {u3: raw_post(u3)}}},
        ],
    )

    u4 = base + "031"
    add(
        "requested_missing_404",
        [
            {"requested_ids": [u4], "response": {"results": {}, "errors": {u4: {"status": 404}}}},
        ],
        seed=[(u4, 1700000001)],
    )

    u5 = base + "041"
    add(
        "requested_missing_no_error",
        [
            {"requested_ids": [u5], "response": {"results": {}}},
        ],
    )

    u6 = base + "051"
    add(
        "requested_statuses_beats_error",
        [
            {
                "requested_ids": [u6],
                "response": {"results": {}, "statuses": {u6: 404}, "errors": {u6: {"status": 500}}},
            },
        ],
        seed=[(u6, 1700000001)],
    )

    u7 = base + "061"
    add(
        "error_only_uses_error_status",
        [
            {"response": {"results": {}, "statuses": {u7: 404}, "errors": {u7: {"status": 500}}}},
        ],
    )

    u8 = base + "071"
    add(
        "requested_null_error",
        [
            {"requested_ids": [u8], "response": {"results": {}, "errors": {u8: None}}},
        ],
    )

    u9 = base + "081"
    add(
        "error_only_null",
        [
            {"response": {"results": {}, "errors": {u9: None}}},
        ],
    )

    u10 = base + "091"
    add(
        "result_status_beats_error",
        [
            {
                "requested_ids": [u10],
                "response": {
                    "results": {u10: raw_post(u10)},
                    "statuses": {u10: 404},
                    "errors": {u10: {"status": 500}},
                },
            },
        ],
    )

    for suffix, status in (
        ("107", "200"),
        ("108", 200),
    ):
        urn = base + suffix
        add(
            f"status_text_{suffix}",
            [
                {
                    "requested_ids": [urn],
                    "response": {"results": {urn: raw_post(urn)}, "statuses": {urn: status}},
                }
            ],
        )

    for suffix, error in (("111", False), ("112", [])):
        urn = base + suffix
        add(
            f"error_value_{suffix}",
            [
                {
                    "requested_ids": [urn],
                    "response": {"results": {urn: raw_post(urn)}, "errors": {urn: error}},
                }
            ],
        )

    u12 = base + "121"
    add(
        "empty_list_maps_are_ignored",
        [
            {
                "requested_ids": [u12],
                "response": {"results": {u12: raw_post(u12)}, "statuses": [], "errors": []},
            }
        ],
    )

    u13 = base + "131"
    add(
        "result_key_mismatch",
        [
            {
                "requested_ids": [u13],
                "response": {"results": {u13: raw_post(u13, id="urn:li:share:770000999")}},
            }
        ],
    )

    u14, u15 = base + "141", base + "142"
    add(
        "unrequested_result",
        [
            {
                "requested_ids": [u14],
                "response": {"results": {u14: raw_post(u14), u15: raw_post(u15)}},
            }
        ],
    )

    u16 = base + "161"
    add(
        "invalid_post_payload",
        [
            {
                "requested_ids": [u16],
                "response": {"results": {u16: raw_post(u16, publishedAt=None)}},
            }
        ],
    )

    u17 = base + "171"
    add(
        "short_reshare_skipped",
        [
            {
                "requested_ids": [u17],
                "response": {
                    "results": {
                        u17: raw_post(u17, commentary="Short reshare", reshareContext={"parent": "urn:li:share:5"})
                    }
                },
            }
        ],
    )

    u18 = base + "181"
    add(
        "requested_short_reshare_imported",
        [
            {
                "requested_ids": [u18],
                "response": {
                    "results": {
                        u18: raw_post(u18, commentary="Short reshare", reshareContext={"parent": "urn:li:share:5"})
                    }
                },
            }
        ],
        seed=[(u18, 1700000001)],
    )

    u19, u20 = base + "191", base + "192"
    add(
        "requested_short_and_missing",
        [
            {
                "requested_ids": [u19, u20],
                "response": {
                    "results": {
                        u19: raw_post(u19, commentary="Short reshare", reshareContext={"parent": "urn:li:share:5"})
                    },
                    "errors": {u20: {"status": 404}},
                },
            }
        ],
        seed=[(u20, 1700000002), (u19, 1700000001)],
    )

    invalid = [
        ("requested_ids_int", {"requested_ids": [1], "response": {"results": {}}}),
        ("requested_ids_string", {"requested_ids": "x", "response": {"results": {}}}),
        ("requested_ids_null", {"requested_ids": None, "response": {"results": {}}}),
        ("results_missing", {"requested_ids": []}),
        ("results_list_empty", {"results": []}),
        ("results_list_nonempty", {"results": [raw_post(base + "201")]}),
        ("statuses_list_nonempty", {"results": {}, "statuses": [1]}),
        ("errors_string", {"results": {}, "errors": "x"}),
        ("response_null", {"requested_ids": [], "response": None}),
        ("response_string", {"requested_ids": [], "response": "x"}),
        ("body_null", None),
        ("body_list", []),
    ]
    for name, payload in invalid:
        add(name, [payload])
    return cases


def python_run(case):
    sys.path.insert(0, str(REFERENCE))
    from linkedin_mirror.queue import Queue, ValidationError

    with tempfile.TemporaryDirectory() as directory:
        queue = Queue(Path(directory) / "queue.sqlite3", ORG)
        with queue.connect() as db:
            for urn, timestamp in case["seed_requests"]:
                db.execute("INSERT INTO requests (urn, requested_at) VALUES (?, ?)", (urn, int(timestamp)))
        responses = []
        for step in case["steps"]:
            try:
                data = queue.prepare(json.loads(step["body"]))
            except ValidationError as exc:
                responses.append({"status": 400, "data": {"error": str(exc)}})
            else:
                responses.append({"status": 200, "data": data})
        urns = set()
        for urn, _ in case["seed_requests"]:
            urns.add(urn)

        def collect(value):
            if isinstance(value, str):
                if value.startswith(("urn:li:share:", "urn:li:ugcPost:", "urn:li:image:")):
                    urns.add(value)
            elif isinstance(value, dict):
                for key, item in value.items():
                    collect(key)
                    collect(item)
            elif isinstance(value, list):
                for item in value:
                    collect(item)

        for step in case["steps"]:
            collect(json.loads(step["body"]))
        with queue.connect() as db:
            placeholders = ",".join("?" for _ in urns) or "''"
            args = sorted(urns)
            jobs = []
            for row in db.execute(
                f"SELECT urn, state, attempts, error FROM jobs WHERE urn IN ({placeholders}) ORDER BY urn", args
            ):
                jobs.append(
                    {
                        "urn": row["urn"],
                        "state": "pending" if row["state"] in ("pending", "ready") else row["state"],
                        "attempts": row["attempts"],
                        "error": row["error"],
                        "ready": row["state"] == "ready",
                    }
                )
            images = []
            for row in db.execute(
                f"SELECT post_urn, position, urn, url, expires, attachment_id, unavailable_attempts AS unavailable "
                f"FROM images WHERE post_urn IN ({placeholders}) ORDER BY post_urn, position",
                args,
            ):
                images.append(
                    {
                        "post_urn": row["post_urn"],
                        "position": row["position"],
                        "urn": row["urn"],
                        "url": row["url"],
                        "expires": row["expires"],
                        "attachment_id": row["attachment_id"],
                        "unavailable": row["unavailable"],
                    }
                )
            seen = [
                {"urn": row["urn"], "outcome": row["outcome"], "reason": row["reason"], "seen": row["seen"]}
                for row in db.execute(
                    f"SELECT urn, outcome, reason, seen FROM seen_posts WHERE urn IN ({placeholders}) ORDER BY urn",
                    args,
                )
            ]
            requests = [
                row["urn"]
                for row in db.execute(f"SELECT urn FROM requests WHERE urn IN ({placeholders}) ORDER BY urn", args)
            ]
    return {"responses": responses, "jobs": jobs, "images": images, "seen": seen, "requests": requests}


def main():
    cases = build_cases()
    plugin = run_plugin(cases)
    for case in cases:
        want = python_run(case)
        got = plugin[case["name"]]
        assert got == want, f"{case['name']}: reference {want!r}, plugin {got!r}"
    print(f"PASS prepare rules ({len(cases)} cases; parse_batch and Queue.prepare parity)")
    transient_requests_test()


def transient_requests_test():
    valid = "urn:li:share:1"
    invalid = "not-a-post"
    image = "urn:li:image:1"
    result = run_plugin(
        [
            {
                "name": "transient_ids",
                "seed_requests": [],
                "steps": [
                    {
                        "body": body(
                            {
                                "requested_ids": [valid, invalid, image],
                                "response": {
                                    "results": {},
                                    "statuses": {valid: 503, invalid: 503, image: 503},
                                },
                            }
                        )
                    }
                ],
            }
        ]
    )["transient_ids"]
    rejected = result["responses"][0]["data"]["rejected"]
    assert rejected == [
        {"id": valid, "reason": "LinkedIn reported status 503"},
        {"id": invalid, "reason": "LinkedIn reported status 503"},
        {"id": image, "reason": "LinkedIn reported status 503"},
    ], rejected
    assert result["requests"] == [valid], result
    print("PASS transient requests (only valid post URNs are asked for again)")


if __name__ == "__main__":
    main()
