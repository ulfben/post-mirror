#!/usr/bin/env python3
"""Print statement coverage per source file from a Clover XML report.

The report comes from the fast PHPUnit suite and only covers the plugin files
that suite executes, not the whole plugin.
"""

import sys
import xml.etree.ElementTree as ET
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
DEFAULT_REPORT = ROOT / "coverage.xml"


def file_rows(root: ET.Element) -> list[tuple[str, int, int]]:
    rows = []
    for node in root.findall(".//file"):
        statements = [line for line in node.findall("line") if line.get("type") == "stmt"]
        if not statements:
            continue
        covered = sum(1 for line in statements if int(line.get("count", "0")) > 0)
        name = node.get("name", "")
        path = Path(name)
        try:
            display = path.resolve().relative_to(ROOT).as_posix()
        except ValueError:
            display = name
        rows.append((display, covered, len(statements)))
    rows.sort()
    return rows


def main() -> int:
    path = Path(sys.argv[1]) if len(sys.argv) > 1 else DEFAULT_REPORT
    if not path.is_file():
        print(f"Coverage report not found: {path}", file=sys.stderr)
        return 1
    root = ET.parse(path).getroot()
    rows = file_rows(root)
    if not rows:
        print(f"No statement coverage in {path}", file=sys.stderr)
        return 1
    print("Fast PHPUnit suite: coverage of the files it executes, not the whole plugin.")
    total_covered = 0
    total_statements = 0
    for name, covered, statements in rows:
        print(f"{name}: {covered}/{statements} statements ({100.0 * covered / statements:.1f}%)")
        total_covered += covered
        total_statements += statements
    print(f"Total: {total_covered}/{total_statements} statements ({100.0 * total_covered / total_statements:.1f}%)")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
