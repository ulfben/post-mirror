"""Refetching an imported post must replace its link rows without breaking /prepare."""

import json
import subprocess
from pathlib import Path

LAB = Path(__file__).resolve().parent.parent / "lab"


def main():
    result = subprocess.run(
        [
            "docker",
            "compose",
            "run",
            "--rm",
            "-T",
            "cli",
            "wp",
            "--path=/var/www/html",
            "eval-file",
            "/tests/refetch_cli.php",
        ],
        cwd=LAB,
        text=True,
        capture_output=True,
        check=False,
    )
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    summary = json.loads(result.stdout.strip().splitlines()[-1])
    assert summary.get("ok") is True, summary
    print(f"PASS refetch ({summary['checks']} checks)")


if __name__ == "__main__":
    main()
