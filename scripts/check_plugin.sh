#!/usr/bin/env bash
# Install the built zip in a clean WordPress, check /status answers 401, and
# run Plugin Check on the installed plugin.
set -euo pipefail
cd "$(dirname "$0")/.."
zip=${1:-dist/post-mirror.zip}
if [ ! -f "$zip" ]; then
    echo "Zip not found: $zip (run python3 scripts/build_zip.py first)" >&2
    exit 1
fi
root=$PWD
case "$zip" in
    dist/*) zip="$root/$zip" ;;
esac
case "$zip" in
    "$root"/dist/*) ;;
    *)
        echo "Zip must be under dist/ so the clean WordPress can mount it" >&2
        exit 2
        ;;
esac
port=${CLEAN_PORT:-8092}
project=${COMPOSE_PROJECT_NAME:-pmir-clean-$$}
db_password=${DB_PASSWORD:-$(openssl rand -hex 24)}
export COMPOSE_PROJECT_NAME="$project"
export BIND_IP=${BIND_IP:-127.0.0.1}
export CLEAN_PORT="$port"
export DB_PASSWORD="$db_password"
compose() { docker compose -f "$root/lab/clean-compose.yaml" "$@"; }
cleanup() { compose down -v >/dev/null 2>&1 || true; }
trap cleanup EXIT
compose up -d --wait db web
host="http://127.0.0.1:$port"
for _ in $(seq 60); do
    curl -s -o /dev/null "$host/" && break
    sleep 1
done
wp() { compose run --rm -T cli wp "$@"; }
wp core install --url="$host" --title="Post Mirror clean check" --admin_user=admin \
    --admin_password="not-a-secret" --admin_email=admin@example.org --skip-email
wp rewrite structure '/%postname%/'
compose exec -T -u www-data web sh -c 'cat > .htaccess' <<'HT'
RewriteEngine On
RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
RewriteRule ^index\.php$ - [L]
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule . /index.php [L]
HT
wp plugin install "/dist/$(basename "$zip")" --activate
status=$(curl -s -o /dev/null -w '%{http_code}' "$host/wp-json/post-mirror/v1/status")
if [ "$status" != "401" ]; then
    echo "Expected 401 from /status, got $status" >&2
    exit 1
fi
echo "Status without a token answered 401"
wp plugin install plugin-check --activate
raw=$(wp plugin check post-mirror --format=json)
printf '%s\n' "$raw"
printf '%s\n' "$raw" | python3 scripts/check_plugin_results.py
