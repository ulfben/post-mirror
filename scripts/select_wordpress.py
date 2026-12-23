#!/usr/bin/env python3
"""Pick the WordPress release to install for the integration tests.

Usage: select_wordpress.py [latest|coming|<major.minor>]
"""

import json
import re
import sys
import urllib.parse
import urllib.request

VERSION_CHECK = "https://api.wordpress.org/core/version-check/1.7/"


def parse_version(version: object) -> tuple[int, ...]:
    match = re.match(r"(\d+(?:\.\d+)*)", str(version))
    if not match:
        raise ValueError(f"Unrecognised WordPress version: {version!r}")
    return tuple(int(part) for part in match.group(1).split("."))


def prerelease_number(version: object) -> int:
    match = re.search(r"(?:RC|beta)(\d+)", str(version), re.IGNORECASE)
    return int(match.group(1)) if match else 0


def fetch_offers(channel: str | None = None, version: str | None = None) -> list[dict]:
    query = {"locale": "en_US", "php": "8.3", "mysql": "10.11"}
    if version:
        query["version"] = version
    if channel:
        query["channel"] = channel
    request = urllib.request.Request(
        f"{VERSION_CHECK}?{urllib.parse.urlencode(query)}",
        headers={"User-Agent": "post-mirror-ci"},
    )
    with urllib.request.urlopen(request, timeout=30) as response:
        payload = json.load(response)
    offers = payload.get("offers")
    if not isinstance(offers, list):
        raise RuntimeError("WordPress version check did not return an offers list")
    return offers


def usable_offers(offers: list[dict]) -> list[dict]:
    return [offer for offer in offers if offer.get("version") and offer.get("download")]


def stable_offer(offers: list[dict]) -> dict:
    for offer in offers:
        if offer.get("response") == "upgrade" and offer.get("version") and offer.get("download"):
            return offer
    candidates = usable_offers(offers)
    if candidates:
        return candidates[0]
    raise RuntimeError("WordPress did not return a stable release offer")


def coming_offer(latest_version: str, offers_by_channel: dict[str, list[dict]]) -> dict:
    latest = parse_version(latest_version)
    for channel in ("rc", "beta"):
        candidates = [
            offer
            for offer in usable_offers(offers_by_channel.get(channel, []))
            if parse_version(offer["version"]) > latest
        ]
        if candidates:
            return max(
                candidates,
                key=lambda offer: (parse_version(offer["version"]), prerelease_number(offer["version"])),
            )
    for offer in usable_offers(offers_by_channel.get("development", [])):
        if parse_version(offer["version"]) > latest:
            return offer
    raise RuntimeError("WordPress did not return a beta, release candidate or nightly build")


def line_offer(target: str, offers: list[dict]) -> dict:
    candidates = [
        offer
        for offer in usable_offers(offers)
        if offer["version"] == target or str(offer["version"]).startswith(target + ".")
    ]
    if not candidates:
        raise RuntimeError(f"WordPress did not return a release for {target}")
    return max(candidates, key=lambda offer: (parse_version(offer["version"]), prerelease_number(offer["version"])))


def main(argv: list[str] | None = None) -> int:
    args = list(sys.argv[1:] if argv is None else argv)
    target = args[0] if args else "latest"
    if target == "latest":
        chosen = stable_offer(fetch_offers())
    elif target == "coming":
        stable = stable_offer(fetch_offers())
        latest_version = str(stable["version"])
        chosen = coming_offer(
            latest_version,
            {
                "rc": fetch_offers("rc", latest_version),
                "beta": fetch_offers("beta", latest_version),
                "development": fetch_offers("development", latest_version),
            },
        )
    elif re.fullmatch(r"\d+(?:\.\d+){1,2}", target):
        chosen = line_offer(target, fetch_offers())
    else:
        print("Usage: select_wordpress.py [latest|coming|<major.minor>]", file=sys.stderr)
        return 2
    print(f"version={chosen['version']}")
    print(f"download={chosen['download']}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
