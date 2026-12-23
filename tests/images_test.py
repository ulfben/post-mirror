"""Run the image response handling checks, including parity with Python."""

import base64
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


def compose(*args, input_text=None):
    return subprocess.run(
        ["docker", "compose", *args],
        cwd=LAB,
        text=True,
        input=input_text,
        capture_output=True,
        check=False,
    )


def post(number, image_urn):
    return {
        "id": f"urn:li:share:{number}",
        "author": ORG,
        "visibility": "PUBLIC",
        "lifecycleState": "PUBLISHED",
        "publishedAt": 1600000000000 + number * 1000,
        "commentary": f"Synthetic post {number}\n\nBody.",
        "content": {"media": {"id": image_urn, "altText": ""}},
    }


def run_php_unit():
    result = compose("run", "--rm", "-T", "cli", "wp", "eval-file", "/tests/images_cli.php")
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    summary = json.loads(result.stdout.strip().splitlines()[-1])
    assert summary.get("ok") is True, summary
    print(f"PASS images ({summary['checks']} checks)")


def parity_payload():
    now = int(time.time())
    image_urns = {
        "valid": "urn:li:image:ParityValid",
        "default_expiry": "urn:li:image:ParityDefault",
        "missing_url": "urn:li:image:ParityMissingUrl",
        "too_soon": "urn:li:image:ParityTooSoon",
        "far_future": "urn:li:image:ParityFarFuture",
        "string_expiry": "urn:li:image:ParityStringExpiry",
        "bool_expiry": "urn:li:image:ParityBoolExpiry",
        "bad_host": "urn:li:image:ParityBadHost",
        "status_404": "urn:li:image:Parity404",
        "status_503": "urn:li:image:Parity503",
        "status_429": "urn:li:image:Parity429",
        "no_status": "urn:li:image:ParityNoStatus",
        "status_false": "urn:li:image:ParityFalse",
        "uppercase_host": "urn:li:image:ParityUpperHost",
        "uppercase_scheme": "urn:li:image:ParityUpperScheme",
        "empty_userinfo": "urn:li:image:ParityEmptyUser",
        "error_only_404": "urn:li:image:ParityErr404",
        "error_only_503": "urn:li:image:ParityErr503",
        "error_only_none": "urn:li:image:ParityErrNone",
        "overlap": "urn:li:image:ParityOverlap",
    }
    posts = [post(9001 + i, urn) for i, urn in enumerate(image_urns.values())]
    results_urn_map = {p["id"]: p for p in posts}
    prepare_body = {
        "requested_ids": [p["id"] for p in posts],
        "response": {"results": results_urn_map},
    }

    def available(urn, url, expires=..., alt=None):
        image = {"id": urn, "status": "AVAILABLE", "downloadUrl": url}
        if expires is not ...:
            image["downloadUrlExpiresAt"] = expires
        if alt is not None:
            image["altText"] = alt
        return image

    results = {}
    for key in (
        "valid",
        "default_expiry",
        "missing_url",
        "too_soon",
        "far_future",
        "string_expiry",
        "bool_expiry",
        "bad_host",
        "status_404",
        "status_503",
        "status_429",
        "no_status",
        "status_false",
        "uppercase_host",
        "uppercase_scheme",
        "empty_userinfo",
        "overlap",
    ):
        urn = image_urns[key]
        if key == "valid":
            results[urn] = available(urn, "https://fake.licdn.com/parity/valid", (now + 3600) * 1000, "Response alt")
        elif key == "default_expiry":
            results[urn] = available(urn, "https://fake.licdn.com/parity/default")
        elif key == "missing_url":
            results[urn] = {"id": urn, "status": "AVAILABLE", "downloadUrlExpiresAt": (now + 3600) * 1000}
        elif key == "too_soon":
            results[urn] = available(urn, "https://fake.licdn.com/parity/soon", (now + 10) * 1000)
        elif key == "far_future":
            results[urn] = available(urn, "https://fake.licdn.com/parity/far", (now + 366 * 24 * 3600) * 1000)
        elif key == "string_expiry":
            results[urn] = available(urn, "https://fake.licdn.com/parity/str", str((now + 3600) * 1000))
        elif key == "bool_expiry":
            results[urn] = available(urn, "https://fake.licdn.com/parity/bool", True)
        elif key == "bad_host":
            results[urn] = available(urn, "https://evil.example.com/parity", (now + 3600) * 1000)
        elif key == "status_404":
            results[urn] = {"id": urn, "status": 404}
        elif key == "status_503":
            results[urn] = {"id": urn, "status": 503}
        elif key == "status_429":
            results[urn] = {"id": urn, "status": 429}
        elif key == "no_status":
            results[urn] = {"id": urn}
        elif key == "status_false":
            results[urn] = {"id": urn, "status": False}
        elif key == "uppercase_host":
            results[urn] = available(urn, "https://FAKE.LICDN.COM/parity/upper", (now + 3600) * 1000)
        elif key == "uppercase_scheme":
            results[urn] = available(urn, "HTTPS://fake.licdn.com/parity/scheme", (now + 3600) * 1000)
        elif key == "empty_userinfo":
            results[urn] = available(urn, "https://@fake.licdn.com/parity/userinfo", (now + 3600) * 1000)
        elif key == "overlap":
            results[urn] = available(urn, "https://fake.licdn.com/parity/overlap", (now + 3600) * 1000)

    results["urn:li:image:ParityBadId"] = {
        "id": "urn:li:image:ParityOtherId",
        "status": "AVAILABLE",
        "downloadUrl": "https://fake.licdn.com/parity/badid",
        "downloadUrlExpiresAt": (now + 3600) * 1000,
    }
    results["urn:li:share:999999"] = {"id": "urn:li:share:999999"}

    errors = {
        image_urns["error_only_404"]: {"status": 404},
        image_urns["error_only_503"]: {"status": 503},
        image_urns["error_only_none"]: {},
        image_urns["overlap"]: {"status": 404},
        "urn:li:share:999998": {"status": 404},
    }
    images_body = {"results": results, "errors": errors}
    return prepare_body, images_body


def test_parity():
    sys.path.insert(0, str(REFERENCE))
    from linkedin_mirror.queue import Queue

    prepare_body, images_body = parity_payload()
    with tempfile.TemporaryDirectory() as directory:
        queue = Queue(Path(directory) / "q.sqlite3", ORG)
        prepared = queue.prepare(prepare_body)
        want = queue.supply_images(images_body)
        with queue.connect() as db:
            want_images = {
                row["urn"]: {
                    "url": row["url"],
                    "expires": row["expires"],
                    "alt": row["alt_text"] or "",
                    "unavailable": row["unavailable_attempts"],
                }
                for row in db.execute("SELECT urn, url, expires, alt_text, unavailable_attempts FROM images")
            }
            want_jobs = {
                row["urn"]: {
                    "state": row["state"],
                    "error": row["error"],
                    "retry_at": row["retry_at"],
                }
                for row in db.execute("SELECT urn, state, error, retry_at FROM jobs")
            }

    payload = base64.b64encode(
        json.dumps(
            {
                "prepare": prepare_body,
                "images": images_body,
            }
        ).encode()
    ).decode()
    result = compose(
        "run",
        "--rm",
        "-T",
        "-e",
        f"PMIR_PARITY_PAYLOAD={payload}",
        "cli",
        "wp",
        "eval-file",
        "/tests/images_parity_cli.php",
    )
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    got = json.loads(result.stdout.strip().splitlines()[-1])

    assert got["prepared"]["accepted"] == prepared["accepted"] == len(prepare_body["response"]["results"]), got[
        "prepared"
    ]
    want_reply = dict(want)
    got_reply = dict(got["supplied"])
    want_reply["rejected"] = sorted(want_reply["rejected"], key=lambda item: (item["id"], item["reason"]))
    got_reply["rejected"] = sorted(got_reply["rejected"], key=lambda item: (item["id"], item["reason"]))
    assert got_reply == want_reply, f"\nwant {json.dumps(want_reply, indent=2)}\ngot  {json.dumps(got_reply, indent=2)}"

    assert got["images"].keys() == want_images.keys(), (got["images"].keys(), want_images.keys())
    for urn, expected in want_images.items():
        actual = got["images"][urn]
        assert actual["url"] == expected["url"], f"{urn} url: want {expected['url']} got {actual['url']}"
        if expected["expires"] is None:
            assert actual["expires"] is None, f"{urn} expires: want null got {actual['expires']}"
        else:
            assert abs(actual["expires"] - expected["expires"]) <= 20, (
                f"{urn} expires: want {expected['expires']} got {actual['expires']}"
            )
        assert actual["alt"] == expected["alt"], f"{urn} alt: want {expected['alt']!r} got {actual['alt']!r}"
        assert actual["unavailable"] == expected["unavailable"], (
            f"{urn} unavailable: want {expected['unavailable']} got {actual['unavailable']}"
        )

    assert got["jobs"].keys() == want_jobs.keys(), (got["jobs"].keys(), want_jobs.keys())
    for urn, expected in want_jobs.items():
        actual = got["jobs"][urn]
        assert actual["error"] == expected["error"], f"{urn} error: want {expected['error']!r} got {actual['error']!r}"
        if expected["retry_at"] == 0:
            assert actual["retry_at"] == 0, f"{urn} retry_at: want 0 got {actual['retry_at']}"
        else:
            assert abs(actual["retry_at"] - expected["retry_at"]) <= 20, (
                f"{urn} retry_at: want {expected['retry_at']} got {actual['retry_at']}"
            )
        if expected["state"] == "ready":
            assert actual["state"] == "pending", f"{urn} state: want pending got {actual['state']}"
        else:
            assert actual["state"] == expected["state"], f"{urn} state: want {expected['state']} got {actual['state']}"
    print(f"PASS images parity ({len(got['images'])} images, {len(got['jobs'])} jobs)")


def main():
    run_php_unit()
    test_parity()


if __name__ == "__main__":
    main()
