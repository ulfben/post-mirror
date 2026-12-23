#!/usr/bin/env bash
# Start a fresh lab for one CI combination and run one test group.
# Usage: scripts/ci_run.sh <apache|nginx> <php-version> <wordpress> <group>
set -euo pipefail
cd "$(dirname "$0")/.."
server=${1:-apache}
php=${2:-8.3}
wordpress=${3:-latest}
group=${4:-all}
case "$server" in
    apache | nginx) ;;
    *)
        echo "Server must be apache or nginx" >&2
        exit 2
        ;;
esac
root=$PWD
env_file="$root/lab/.env"
backup=""
if [ -f "$env_file" ]; then
    backup=$(mktemp)
    cp "$env_file" "$backup"
fi
cleanup() {
    (cd "$root/lab" && docker compose down -v >/dev/null 2>&1) || true
    if [ -n "$backup" ]; then
        cp "$backup" "$env_file"
        python3 -c 'import sys; from pathlib import Path; Path(sys.argv[1]).unlink(missing_ok=True)' "$backup"
    else
        python3 -c 'from pathlib import Path; Path("lab/.env").unlink(missing_ok=True)'
    fi
}
trap cleanup EXIT
selected=$(python3 scripts/select_wordpress.py "$wordpress")
wp_version=$(printf '%s\n' "$selected" | sed -n 's/^version=//p')
wp_download=$(printf '%s\n' "$selected" | sed -n 's/^download=//p')
if [ -z "$wp_version" ] || [ -z "$wp_download" ]; then
    echo "Could not select WordPress $wordpress" >&2
    exit 1
fi
echo "Testing $server, PHP $php, WordPress $wp_version ($wordpress), group $group"
slug=$(printf '%s' "$wordpress" | tr '.:/' '---')
export SITE_HOST=${SITE_HOST:-127.0.0.1}
export BIND_IP=${BIND_IP:-127.0.0.1}
export LAB_PORT=${LAB_PORT:-8090}
export COMPOSE_PROJECT_NAME=${COMPOSE_PROJECT_NAME:-"pmir-ci-${server}-${php//./-}-${slug}-${group}"}
export WEB_SERVER="$server"
export CLI_IMAGE="wordpress:cli-php${php}"
if [ "$server" = "nginx" ]; then
    export WEB_IMAGE="wordpress:php${php}-fpm"
    export COMPOSE_FILE=compose.nginx.yaml
else
    export WEB_IMAGE="wordpress:php${php}-apache"
    unset COMPOSE_FILE
fi
export WP_VERSION="$wp_version"
export WP_DOWNLOAD="$wp_download"
export LAB_ENV_RESET=1
bash lab/setup.sh
bash scripts/run_tests.sh "$group"
