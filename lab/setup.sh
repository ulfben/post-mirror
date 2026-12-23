#!/usr/bin/env bash
# Start the test site and install WordPress and the plugin. Safe to run again.
# Secrets are generated into lab/.env and never printed.
set -euo pipefail
cd "$(dirname "$0")"
if [ ! -f .env ]; then
    umask 077
    {
        echo "SITE_HOST=$(tailscale status --json | python3 -c 'import json,sys; print(json.load(sys.stdin)["Self"]["DNSName"].rstrip("."))')"
        echo "BIND_IP=$(tailscale ip -4)"
        echo "DB_PASSWORD=$(openssl rand -hex 24)"
        echo "ADMIN_PASSWORD=$(openssl rand -hex 12)"
        echo "MIRROR_TOKEN=$(openssl rand -hex 32)"
    } > .env
fi
set -a; . ./.env; set +a
wp() { docker compose run --rm -T cli wp "$@"; }
docker compose up -d --wait db
docker compose up -d web
for _ in $(seq 60); do
    curl -s -o /dev/null "http://$SITE_HOST:8088/" && break
    sleep 1
done
wp core is-installed 2>/dev/null || wp core install --url="http://$SITE_HOST:8088" --title="Post Mirror test" \
    --admin_user=tester --admin_password="$ADMIN_PASSWORD" --admin_email=test@example.com --skip-email
wp rewrite structure '/%postname%/'
docker compose exec -T -u www-data web sh -c 'cat > .htaccess' <<'HT'
RewriteEngine On
RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
RewriteRule ^index\.php$ - [L]
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule . /index.php [L]
HT
wp plugin activate post-mirror
wp option update blog_public 0
wp option update pmir_author 1
wp option update pmir_organization "${ORGANIZATION_URN:-urn:li:organization:123456}"
wp option update pmir_token_hash "$(printf %s "$MIRROR_TOKEN" | sha256sum | cut -d' ' -f1)" >/dev/null
echo "Site: http://$SITE_HOST:8088  (login: tester, password in lab/.env)"
