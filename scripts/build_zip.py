#!/usr/bin/env python3
"""Build dist/post-mirror.zip containing the plugin and nothing else."""

import sys
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SOURCE = ROOT / "plugin" / "post-mirror"
OUTPUT = ROOT / "dist" / "post-mirror.zip"
REQUIRED = ("post-mirror.php", "uninstall.php", "readme.txt", "LICENSE")
FIXED_TIMESTAMP = (2026, 1, 1, 0, 0, 0)


def plugin_files() -> list[Path]:
    files = []
    for path in sorted(SOURCE.rglob("*")):
        if not path.is_file():
            continue
        relative = path.relative_to(SOURCE)
        if any(part.startswith(".") for part in relative.parts):
            continue
        if relative.name in {"Thumbs.db", "desktop.ini"}:
            continue
        files.append(path)
    return files


def main() -> int:
    missing = [name for name in REQUIRED if not (SOURCE / name).is_file()]
    if missing:
        print(f"Missing plugin files: {', '.join(missing)}", file=sys.stderr)
        return 1
    files = plugin_files()
    OUTPUT.parent.mkdir(parents=True, exist_ok=True)
    with zipfile.ZipFile(OUTPUT, "w", compression=zipfile.ZIP_DEFLATED) as archive:
        for path in files:
            relative = path.relative_to(SOURCE)
            info = zipfile.ZipInfo(f"post-mirror/{relative.as_posix()}", date_time=FIXED_TIMESTAMP)
            info.compress_type = zipfile.ZIP_DEFLATED
            info.external_attr = 0o644 << 16
            archive.writestr(info, path.read_bytes())
    print(f"Built {OUTPUT.relative_to(ROOT)} with {len(files)} files")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
