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

    # A real system cron usually sets DISABLE_WP_CRON. The event is healthy
    # when scheduled; only an overdue event needs attention.
    try:
        php_json(
            'require "/var/www/html/wp-load.php"; wp_clear_scheduled_hook("pmir_tick"); '
            'wp_schedule_event(time() + 60, "pmir_minute", "pmir_tick"); echo json_encode(true);'
        )
        disabled_cron = php_json(
            'define("DISABLE_WP_CRON", true); require "/var/www/html/wp-load.php"; '
            "echo json_encode(pmir_site_health_cron());"
        )
        assert disabled_cron["status"] == "good", disabled_cron
        assert disabled_cron["test"] == "pmir_cron" and disabled_cron["badge"]["color"] == "green", disabled_cron
        stale_cron = php_json(
            'define("DISABLE_WP_CRON", true); require "/var/www/html/wp-load.php"; '
            "wp_clear_scheduled_hook('pmir_tick');"
            "wp_schedule_event(time() - 600, 'pmir_minute', 'pmir_tick');"
            "echo json_encode(pmir_site_health_cron());"
        )
        assert stale_cron["status"] == "recommended", stale_cron
        assert stale_cron["badge"]["color"] == "orange", stale_cron
    finally:
        php_json(
            'require "/var/www/html/wp-load.php"; wp_clear_scheduled_hook("pmir_tick"); '
            'wp_schedule_event(time() + 60, "pmir_minute", "pmir_tick"); echo json_encode(true);'
        )

    local = php_json(
        'define("WP_ENVIRONMENT_TYPE", "local"); require "/var/www/html/wp-load.php"; '
        '$saved = get_option("home"); update_option("home", "http://example.test", false); '
        '$result = ["needs" => pmir_site_needs_https(), "test" => pmir_site_health_https()]; '
        'update_option("home", $saved, false); echo json_encode($result);'
    )
    assert local["needs"] is False, local
    assert local["test"]["status"] == "good" and local["test"]["test"] == "pmir_https", local

    print(f"PASS commands ({summary['checks']} checks + system-cron states)")


if __name__ == "__main__":
    main()
