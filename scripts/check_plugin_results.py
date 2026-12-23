#!/usr/bin/env python3
"""Print Plugin Check findings from stdin and fail if any remain."""

import json
import sys


def main() -> int:
    current = ""
    errors = 0
    warnings = 0
    findings = 0
    for line in sys.stdin:
        text = line.strip()
        if text.startswith("FILE:"):
            current = text[5:].strip()
        elif text.startswith("["):
            for item in json.loads(text):
                kind = str(item.get("type", "UNKNOWN"))
                findings += 1
                if kind == "ERROR":
                    errors += 1
                elif kind == "WARNING":
                    warnings += 1
                print(f"{current}:{item.get('line')}: {kind} {item.get('code')}: {item.get('message')}")
    print(f"Plugin Check: {errors} errors, {warnings} warnings")
    return 1 if findings else 0


if __name__ == "__main__":
    raise SystemExit(main())
