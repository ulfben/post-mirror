"""Run the link-expansion, page-title and address-safety checks."""

import json
import os
import subprocess
from pathlib import Path

REPO = Path(__file__).resolve().parent.parent
LAB = REPO / "lab"
CLI_IMAGE = os.environ.get("CLI_IMAGE", "wordpress:cli-php8.3")


def compose(*args, input_text=None):
    return subprocess.run(
        ["docker", "compose", *args],
        cwd=LAB,
        text=True,
        input=input_text,
        capture_output=True,
        check=False,
    )


def run_php_unit():
    result = subprocess.run(
        ["docker", "compose", "run", "--rm", "-T", "cli", "wp", "eval-file", "/tests/links_cli.php"],
        cwd=LAB,
        text=True,
        capture_output=True,
        check=False,
    )
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    summary = json.loads(result.stdout.strip().splitlines()[-1])
    assert summary.get("ok") is True, summary
    big = summary.get("big", {})
    print(
        f"PASS links ({summary['checks']} checks; 512000 bytes: "
        f"{big.get('seconds', 0):.3f}s +{big.get('memory_mb', 0):.1f}MB)"
    )


def run_http_checks():
    network = f"pmir-http-{os.getpid()}"
    server = f"pmir-http-server-{os.getpid()}"
    web = compose("ps", "-q", "web").stdout.strip()
    if not web:
        raise SystemExit("web container is not running")
    created = subprocess.run(
        ["docker", "network", "create", "--subnet", "93.184.216.0/24", network],
        text=True,
        capture_output=True,
        check=False,
    )
    if created.returncode != 0:
        raise SystemExit(created.stderr or created.stdout)
    started = False
    connected = False
    try:
        result = subprocess.run(
            ["docker", "network", "connect", "--ip", "93.184.216.3", network, web],
            text=True,
            capture_output=True,
            check=False,
        )
        if result.returncode != 0:
            raise SystemExit(result.stderr or result.stdout)
        connected = True
        launched = subprocess.run(
            [
                "docker",
                "run",
                "--rm",
                "-d",
                "--name",
                server,
                "--network",
                network,
                "--ip",
                "93.184.216.2",
                "--entrypoint",
                "php",
                "-v",
                f"{REPO / 'tests'}:/srv:ro",
                CLI_IMAGE,
                "-S",
                "93.184.216.2:80",
                "/srv/links_http_router.php",
            ],
            text=True,
            capture_output=True,
            check=False,
        )
        if launched.returncode != 0:
            raise SystemExit(launched.stderr or launched.stdout)
        started = True
        script = (REPO / "tests" / "links_http_cli.php").read_text()
        result = compose("exec", "-T", "web", "php", input_text=script)
    finally:
        if started:
            subprocess.run(["docker", "stop", server], capture_output=True, check=False)
        if connected:
            subprocess.run(["docker", "network", "disconnect", network, web], capture_output=True, check=False)
        subprocess.run(["docker", "network", "rm", network], capture_output=True, check=False)
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    summary = json.loads(result.stdout.strip().splitlines()[-1])
    assert summary.get("ok") is True, summary
    print(f"PASS http safety and redirects ({summary['checks']} checks)")


def main():
    run_php_unit()
    run_http_checks()


if __name__ == "__main__":
    main()
