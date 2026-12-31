#!/usr/bin/env bash
# Run every quick check at the same time and report one line for each.
set -uo pipefail
cd "$(dirname "$0")/.." || exit 1

output_dir=$(mktemp -d)
trap 'rm -rf "$output_dir"' EXIT

names=()
pids=()

run_check() {
    local name=$1
    shift
    (
        set +e
        "$@"
        status=$?
        printf '%s\n' "$status" > "$output_dir/$name.status"
        exit "$status"
    ) > "$output_dir/$name.log" 2>&1 &
    pids+=("$!")
    names+=("$name")
}

need_command() {
    local tool=$1
    local hint=$2
    if command -v "$tool" >/dev/null 2>&1; then
        return 0
    fi
    printf 'Missing %s. %s\n' "$tool" "$hint" >&2
    return 127
}

php_mode=none
if command -v php >/dev/null 2>&1 && php -r 'exit(PHP_VERSION_ID >= 80100 ? 0 : 1);' >/dev/null 2>&1; then
    php_mode=local
elif command -v docker >/dev/null 2>&1; then
    php_mode=docker
fi

run_php() {
    case "$php_mode" in
        local)
            php "$@"
            ;;
        docker)
            docker run --rm -v "$PWD:$PWD" -w "$PWD" php:8.1-cli php "$@"
            ;;
        *)
            printf 'Missing PHP 8.1 or newer and Docker. Install PHP 8.1 or newer (https://www.php.net/downloads.php) or Docker (https://docs.docker.com/get-docker/).\n' >&2
            return 127
            ;;
    esac
}

run_composer() {
    if command -v composer >/dev/null 2>&1; then
        composer "$@"
    elif command -v docker >/dev/null 2>&1; then
        docker run --rm -v "$PWD:$PWD" -w "$PWD" composer:2 composer "$@"
    else
        printf 'Missing Composer and Docker. Install Composer (https://getcomposer.org/download/) or Docker (https://docs.docker.com/get-docker/).\n' >&2
        return 127
    fi
}

check_composer_validate() {
    run_composer validate --strict
}

check_composer_audit() {
    run_composer audit
}

check_php_cs_fixer() {
    run_php vendor/bin/php-cs-fixer fix --dry-run --diff --using-cache=no
}

check_phpstan() {
    run_php vendor/bin/phpstan analyse --no-progress --memory-limit=1G
}

check_phpcs() {
    run_php vendor/bin/phpcs --standard=phpcs.xml.dist -s
}

check_phpunit() {
    bash scripts/install_wordpress.sh || return $?
    run_php vendor/bin/phpunit --configuration phpunit.xml.dist
}

check_ruff_format() {
    need_command ruff 'Install it with: python3 -m pip install -r requirements-dev.txt' || return 127
    ruff format --check .
}

check_ruff_check() {
    need_command ruff 'Install it with: python3 -m pip install -r requirements-dev.txt' || return 127
    ruff check .
}

check_mypy() {
    need_command mypy 'Install it with: python3 -m pip install -r requirements-dev.txt' || return 127
    mypy
}

check_shellcheck() {
    need_command shellcheck 'Install it with: python3 -m pip install -r requirements-dev.txt' || return 127
    shellcheck lab/setup.sh scripts/*.sh tests/public_test.sh
}

check_actionlint() {
    need_command actionlint 'Install it with: python3 -m pip install -r requirements-dev.txt' || return 127
    actionlint
}

check_zip() {
    need_command python3 'Install Python 3.11 or newer.' || return 127
    python3 scripts/build_zip.py && python3 scripts/check_zip.py
}

run_check "composer validate" check_composer_validate
run_check "composer audit" check_composer_audit
run_check "php-cs-fixer" check_php_cs_fixer
run_check "phpstan" check_phpstan
run_check "phpcs" check_phpcs
run_check "phpunit" check_phpunit
run_check "ruff format" check_ruff_format
run_check "ruff check" check_ruff_check
run_check "mypy" check_mypy
run_check "shellcheck" check_shellcheck
run_check "actionlint" check_actionlint
run_check "zip build and check" check_zip

wait "${pids[@]}" 2>/dev/null || true

failed=0
for name in "${names[@]}"; do
    status=1
    status_file="$output_dir/$name.status"
    if [ -f "$status_file" ]; then
        status=$(cat "$status_file")
    fi
    if [ "$status" -eq 0 ]; then
        printf 'PASS %s\n' "$name"
    else
        printf 'FAIL %s\n' "$name"
        if [ -f "$output_dir/$name.log" ]; then
            cat "$output_dir/$name.log"
        fi
        failed=1
    fi
done
if [ "$failed" -ne 0 ]; then
    exit 1
fi
