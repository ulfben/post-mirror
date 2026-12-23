#!/usr/bin/env python3
"""Install the Post Mirror formatting hook in this clone."""

import stat
import subprocess
from pathlib import Path

HOOK = """#!/bin/sh
set -e
root=$(git rev-parse --show-toplevel)
if [ -x "$root/.venv/bin/python" ]; then
    py="$root/.venv/bin/python"
elif [ -x "$root/.venv/Scripts/python.exe" ]; then
    py="$root/.venv/Scripts/python.exe"
elif command -v python3 >/dev/null 2>&1; then
    py=python3
elif command -v python >/dev/null 2>&1; then
    py=python
else
    echo "Post Mirror: Python is needed for the formatting hook." >&2
    exit 1
fi
exec "$py" "$root/scripts/format_staged.py" "$@"
"""


def main() -> int:
    hook = Path(subprocess.check_output(["git", "rev-parse", "--git-path", "hooks/pre-commit"], text=True).strip())
    hook.write_text(HOOK, encoding="utf-8", newline="\n")
    hook.chmod(hook.stat().st_mode | stat.S_IXUSR | stat.S_IXGRP | stat.S_IXOTH)
    print(f"Installed {hook}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
