#!/usr/bin/env bash
# Run one group of tests against the lab that lab/setup.sh started.
set -euo pipefail
cd "$(dirname "$0")/.."
group=${1:-all}
if [ ! -f lab/.env ]; then
    echo "lab/.env not found; run lab/setup.sh or scripts/ci_run.sh first." >&2
    exit 1
fi
set -a
# shellcheck source=/dev/null
. lab/.env
set +a
export LWM_REFERENCE="${LWM_REFERENCE:-$PWD/reference}"

run_phpunit_lab() {
    local root=$PWD
    (
        cd "$root/lab"
        docker compose run --rm -T --entrypoint php \
            -v "$root/vendor:/repo/vendor:ro" \
            -v "$root/phpunit-lab.xml:/repo/phpunit-lab.xml:ro" \
            -v "$root/tests/phpunit:/repo/tests/phpunit:ro" \
            -w /repo \
            cli /repo/vendor/bin/phpunit --configuration /repo/phpunit-lab.xml
    )
}

run_unit() {
    for test in parity_test links_test images_test link_steps_test link_budget_test reshare_test automatic_requests_test find_rules_test prepare_test refetch_test commands_test schema_test uninstall_test db_errors_test round_test interrupted_test; do
        echo "=== $test"
        python3 "tests/$test.py"
    done
    echo "=== phpunit lab"
    run_phpunit_lab
    echo "=== test_blueprints"
    python3 tests/test_blueprints.py
}

run_web() {
    for test in admin_test admin_commands_test work_test blueprints_replay_test; do
        echo "=== $test"
        python3 "tests/$test.py"
    done
    echo "=== poc fast"
    python3 tests/poc_test.py contract parity expired noloopback quiet
}

run_bulk() {
    echo "=== poc bulk"
    python3 tests/poc_test.py bulk
}

run_killed() {
    echo "=== poc killed"
    python3 tests/poc_test.py killed
}

run_import() {
    echo "=== poc import"
    python3 tests/poc_test.py contract expired
}

case "$group" in
    unit) run_unit ;;
    web) run_web ;;
    bulk) run_bulk ;;
    killed) run_killed ;;
    import) run_import ;;
    all)
        run_unit
        run_web
        run_bulk
        run_killed
        ;;
    *)
        echo "Usage: scripts/run_tests.sh [unit|web|bulk|killed|import|all]" >&2
        exit 2
        ;;
esac
