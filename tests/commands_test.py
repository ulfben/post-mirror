"""Run the fetch, reconcile, report, retry-all, list and Site Health checks."""

import json
import subprocess
from pathlib import Path

LAB = Path(__file__).resolve().parent.parent / "lab"


def compose(*args):
    return subprocess.run(
        ["docker", "compose", *args],
        cwd=LAB,
        text=True,
        capture_output=True,
        check=False,
    )


def php_json(code, *flags):
    result = compose("run", "--rm", "-T", "cli", "php", *flags, "-r", code)
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    return json.loads(result.stdout.strip().splitlines()[-1])


def main():
    result = compose("run", "--rm", "-T", "cli", "wp", "--path=/var/www/html", "eval-file", "/tests/commands_cli.php")
    if result.returncode != 0:
        raise SystemExit(result.stderr or result.stdout)
    summary = json.loads(result.stdout.strip().splitlines()[-1])
    assert summary.get("ok") is True, summary

    no_curl = php_json(
        'require "/var/www/html/wp-load.php"; echo json_encode(pmir_site_health_curl());',
        "-d",
        "disable_functions=curl_init,curl_version",
    )
    assert no_curl["status"] == "critical", no_curl
    assert "not available" in no_curl["label"], no_curl

    disabled_cron = php_json(
        'define("DISABLE_WP_CRON", true); require "/var/www/html/wp-load.php"; '
        "echo json_encode(pmir_site_health_cron());"
    )
    assert disabled_cron["status"] == "critical", disabled_cron
    assert "disabled" in disabled_cron["label"], disabled_cron

    print(f"PASS commands ({summary['checks']} checks + disabled cURL and WP-Cron states)")


if __name__ == "__main__":
    main()
