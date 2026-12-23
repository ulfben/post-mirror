"""Run the saved link-step end-to-end checks."""

import json
import subprocess
from pathlib import Path

LAB = Path(__file__).resolve().parent.parent / "lab"


def main():
    result = subprocess.run(
        ["docker", "compose", "run", "--rm", "-T", "cli", "wp", "eval-file", "/tests/link_steps_cli.php"],
        cwd=LAB,
        text=True,
        capture_output=True,
        check=False,
    )
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    summary = json.loads(result.stdout.strip().splitlines()[-1])
    assert summary.get("ok") is True, summary
    print(f"PASS link steps ({summary['checks']} checks)")


if __name__ == "__main__":
    main()
