#!/usr/bin/env python3
"""Check that the built plugin zip contains the plugin and nothing else."""

import sys
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SOURCE = ROOT / "plugin" / "post-mirror"
DEFAULT_ZIP = ROOT / "dist" / "post-mirror.zip"
REQUIRED = {
    "post-mirror/post-mirror.php",
    "post-mirror/uninstall.php",
    "post-mirror/readme.txt",
    "post-mirror/LICENSE",
}
FORBIDDEN_PARTS = {"tests", "lab", "vendor", "node_modules", ".git", "dist", ".wp-cache", ".phpunit.cache"}
FORBIDDEN_NAMES = {
    "composer.json",
    "composer.lock",
    "pyproject.toml",
    "requirements-dev.in",
    "requirements-dev.txt",
    "README.md",
    "CONTRIBUTING.md",
    "SECURITY.md",
    "AGENTS.md",
    "phpcs.xml.dist",
    "phpstan.neon.dist",
    "phpunit.xml.dist",
    "phpunit-lab.xml",
    "coverage.xml",
    "infection.json",
    ".php-cs-fixer.dist.php",
}


def source_files() -> set[str]:
    return {
        f"post-mirror/{path.relative_to(SOURCE).as_posix()}"
        for path in SOURCE.rglob("*")
        if path.is_file() and not any(part.startswith(".") for part in path.relative_to(SOURCE).parts)
    }


def check(names: list[str]) -> list[str]:
    problems = []
    if len(names) != len(set(names)):
        problems.append("duplicate entries")
    for name in names:
        parts = Path(name).parts
        if not name.startswith("post-mirror/") or len(parts) < 2:
            problems.append(f"entry outside post-mirror/: {name}")
        if any(part in FORBIDDEN_PARTS for part in parts):
            problems.append(f"development path in zip: {name}")
        if parts and parts[-1] in FORBIDDEN_NAMES:
            problems.append(f"development file in zip: {name}")
    missing = sorted(REQUIRED - set(names))
    if missing:
        problems.append("missing required files: " + ", ".join(missing))
    expected = source_files()
    extra = sorted(set(names) - expected)
    absent = sorted(expected - set(names))
    if extra:
        problems.append("not in plugin/post-mirror/: " + ", ".join(extra))
    if absent:
        problems.append("not in zip: " + ", ".join(absent))
    return problems


def main() -> int:
    path = Path(sys.argv[1]) if len(sys.argv) > 1 else DEFAULT_ZIP
    if not path.is_file():
        print(f"Zip not found: {path}", file=sys.stderr)
        return 1
    with zipfile.ZipFile(path) as archive:
        names = archive.namelist()
    for name in sorted(names):
        print(name)
    problems = check(names)
    if problems:
        for problem in problems:
            print(f"ERROR: {problem}", file=sys.stderr)
        return 1
    print(f"OK {len(names)} files")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
