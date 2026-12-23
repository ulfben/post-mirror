#!/usr/bin/env python3
"""Format the staged PHP and Python files without staging unstaged changes.

The git hook runs this before each commit. It formats the content in the index,
not the working tree, so a partly staged file keeps its unstaged part out of the
commit. When the working tree has unstaged changes, a three-way merge applies
the formatting to it and leaves the unstaged changes in place.
"""

import shutil
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(subprocess.check_output(["git", "rev-parse", "--show-toplevel"], text=True).strip())


def require(name: str, *candidates: Path) -> str:
    for candidate in candidates:
        if candidate.is_file():
            return str(candidate)
    found = shutil.which(name)
    if found:
        return found
    raise SystemExit(f"Post Mirror: {name} is required for the formatting hook but was not found.")


def git(*args: str, input_bytes: bytes | None = None) -> bytes:
    result = subprocess.run(["git", *args], check=False, cwd=ROOT, input=input_bytes, capture_output=True)
    if result.returncode != 0:
        raise SystemExit(result.stderr.decode("utf-8", "replace").strip() or "git failed")
    return result.stdout


def formatter(relative: Path) -> list[str] | None:
    if relative.suffix == ".php":
        php = require("php")
        fixer = require("php-cs-fixer", ROOT / "vendor" / "bin" / "php-cs-fixer")
        return [php, fixer, "fix", f"--config={ROOT / '.php-cs-fixer.dist.php'}", "--using-cache=no", "--quiet"]
    if relative.suffix == ".py":
        ruff = require("ruff", ROOT / ".venv" / "bin" / "ruff", ROOT / ".venv" / "Scripts" / "ruff.exe")
        return [ruff, "format", "--stdin-filename", str(relative), "-"]
    return None


def format_bytes(relative: Path, staged: bytes, command: list[str]) -> bytes:
    if relative.suffix == ".py":
        result = subprocess.run(command, check=False, cwd=ROOT, input=staged, capture_output=True)
        if result.returncode != 0:
            raise SystemExit(result.stderr.decode("utf-8", "replace").strip())
        return result.stdout
    with tempfile.NamedTemporaryFile(suffix=".php", delete=False) as handle:
        handle.write(staged)
        temporary = Path(handle.name)
    try:
        result = subprocess.run([*command, str(temporary)], check=False, cwd=ROOT, capture_output=True)
        if result.returncode != 0:
            raise SystemExit(
                result.stderr.decode("utf-8", "replace").strip() or result.stdout.decode("utf-8", "replace")
            )
        return temporary.read_bytes()
    finally:
        temporary.unlink(missing_ok=True)


def update_working_tree(relative: Path, staged: bytes, formatted: bytes) -> bool:
    path = ROOT / relative
    if not path.is_file():
        return True
    working = path.read_bytes()
    if working == staged:
        path.write_bytes(formatted)
        return True
    with tempfile.TemporaryDirectory() as directory:
        temporary = Path(directory)
        ours, base, theirs = temporary / "ours", temporary / "base", temporary / "theirs"
        ours.write_bytes(working)
        base.write_bytes(staged)
        theirs.write_bytes(formatted)
        result = subprocess.run(
            ["git", "merge-file", "-p", str(ours), str(base), str(theirs)],
            check=False,
            cwd=ROOT,
            capture_output=True,
        )
    if result.returncode != 0:
        return False
    path.write_bytes(result.stdout)
    return True


def main() -> int:
    staged_output = git("diff", "--cached", "--name-only", "--diff-filter=ACMR", "-z")
    files = [Path(name) for name in staged_output.decode("utf-8").split("\0") if name]
    formatted_files = []
    for relative in files:
        command = formatter(relative)
        if command is None:
            continue
        staged = git("show", f":{relative.as_posix()}")
        formatted = format_bytes(relative, staged, command)
        if formatted == staged:
            continue
        entries = git("ls-files", "-s", "--", relative.as_posix()).decode("utf-8").splitlines()
        if not entries:
            continue
        mode = entries[0].split()[0]
        blob = git("hash-object", "-w", "--stdin", input_bytes=formatted).decode("utf-8").strip()
        git("update-index", "--add", "--cacheinfo", f"{mode},{blob},{relative.as_posix()}")
        if not update_working_tree(relative, staged, formatted):
            print(
                f"Post Mirror: formatted {relative} in the index; its unstaged changes did not merge cleanly, "
                "so the working file was left alone.",
                file=sys.stderr,
            )
        formatted_files.append(relative)
    if formatted_files:
        print("Post Mirror formatted: " + ", ".join(str(path) for path in formatted_files))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
