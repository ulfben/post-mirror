#!/usr/bin/env bash
# Start the test site and install WordPress and the plugin. Safe to run again.
# Secrets are generated into lab/.env and never printed.
set -euo pipefail
cd "$(dirname "$0")"
if [ ! -f .env ] || [ "${LAB_ENV_RESET:-0}" = "1" ]; then
    umask 077
    site_host=${SITE_HOST:-$(tailscale status --json | python3 -c 'import json,sys; print(json.load(sys.stdin)["Self"]["DNSName"].rstrip("."))')}
    bind_ip=${BIND_IP:-$(tailscale ip -4)}
    lab_port=${LAB_PORT:-8088}
    lab_tunnel_port=${LAB_TUNNEL_PORT:-8089}
    project_name=${COMPOSE_PROJECT_NAME:-post-mirror}
    web_server=${WEB_SERVER:-apache}
    {
        echo "SITE_HOST=$site_host"
        echo "BIND_IP=$bind_ip"
        echo "LAB_PORT=$lab_port"
        echo "LAB_TUNNEL_PORT=$lab_tunnel_port"
        echo "COMPOSE_PROJECT_NAME=$project_name"
        echo "WEB_SERVER=$web_server"
        [ -z "${COMPOSE_FILE:-}" ] || echo "COMPOSE_FILE=$COMPOSE_FILE"
        [ -z "${WEB_IMAGE:-}" ] || echo "WEB_IMAGE=$WEB_IMAGE"
        [ -z "${CLI_IMAGE:-}" ] || echo "CLI_IMAGE=$CLI_IMAGE"
        echo "DB_PASSWORD=$(openssl rand -hex 24)"
        echo "ADMIN_PASSWORD=$(openssl rand -hex 12)"
        echo "MIRROR_TOKEN=$(openssl rand -hex 32)"
    } > .env
fi
set -a
# shellcheck source=/dev/null
. ./.env
set +a
if [ "${WEB_SERVER:-apache}" = "nginx" ] && [ -z "${COMPOSE_FILE:-}" ]; then
    export COMPOSE_FILE=compose.nginx.yaml
fi
mkdir -p .generated
sed "s/8088/$LAB_PORT/g; s/8089/$LAB_TUNNEL_PORT/g" ports.conf > .generated/ports.conf
sed "s/8088/$LAB_PORT/g; s/8089/$LAB_TUNNEL_PORT/g" vhost.conf > .generated/vhost.conf
sed "s/8088/$LAB_PORT/g" nginx.conf > .generated/nginx.conf
wp() { docker compose run --rm -T cli wp "$@"; }
docker compose up -d --wait db
docker compose up -d
# nginx serves 403 or 404 while the web container copies WordPress into the
# shared volume, and 502 until PHP-FPM is running.
for _ in $(seq 60); do
    code=$(curl -s -o /dev/null -w '%{http_code}' "http://$SITE_HOST:$LAB_PORT/" || true)
    case "$code" in
        000 | 403 | 404 | 502 | 503 | 504) ;;
        *) break ;;
    esac
    sleep 1
done
if [ -n "${WP_DOWNLOAD:-}" ] || [ -n "${WP_VERSION:-}" ]; then
    docker compose run --rm -T -u 0 --entrypoint sh cli -c '
        for path in /var/www/html/* /var/www/html/.[!.]*; do
            [ -e "$path" ] || continue
            case "$path" in
                /var/www/html/wp-content | /var/www/html/wp-config.php | /var/www/html/.[!.]*) ;;
                *) rm -rf -- "$path" ;;
            esac
        done
        for path in /var/www/html/wp-content/*; do
            [ -e "$path" ] || continue
            case "$path" in
                /var/www/html/wp-content/plugins | /var/www/html/wp-content/mu-plugins) ;;
                *) rm -rf -- "$path" ;;
            esac
        done
        for path in /var/www/html/wp-content/plugins/*; do
            [ -e "$path" ] || continue
            case "$path" in
                /var/www/html/wp-content/plugins/post-mirror) ;;
                *) rm -rf -- "$path" ;;
            esac
        done
    '
    if [ -n "${WP_DOWNLOAD:-}" ]; then
        wp core download "$WP_DOWNLOAD" --force
    else
        wp core download --version="$WP_VERSION" --force
    fi
    wp config create --dbname=wordpress --dbuser=wordpress --dbpass="$DB_PASSWORD" --dbhost=db --skip-check --force
fi
wp core is-installed 2>/dev/null || wp core install --url="http://$SITE_HOST:$LAB_PORT" --title="Post Mirror test" \
    --admin_user=tester --admin_password="$ADMIN_PASSWORD" --admin_email=test@example.com --skip-email
wp rewrite structure '/%postname%/'
if [ "${WEB_SERVER:-apache}" != "nginx" ]; then
    docker compose exec -T -u www-data web sh -c 'cat > .htaccess' <<'HT'
RewriteEngine On
RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
RewriteRule ^index\.php$ - [L]
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule . /index.php [L]
HT
fi
# Synthetic images for the image checks; fake-linkedin-cdn.php serves these.
docker compose exec -T web php -r '
$dir = "/var/www/html/wp-content/uploads/fixtures";
@mkdir($dir, 0755, true);
function pmir_fixture($path, $w, $h) {
    $im = imagecreatetruecolor($w, $h);
    for ($y = 0; $y < $h; $y += 8) {
        $c = imagecolorallocate($im, ($y * 7) % 256, ($y * 13) % 256, ($y * 29) % 256);
        imagefilledrectangle($im, 0, $y, $w, min($h, $y + 8), $c);
    }
    imagejpeg($im, $path, 85);
    imagedestroy($im);
}
pmir_fixture("$dir/photo.jpg", 1600, 1200);
pmir_fixture("$dir/huge.jpg", 4000, 3000);
chmod($dir, 0755);
chmod("$dir/photo.jpg", 0644);
chmod("$dir/huge.jpg", 0644);
'
wp plugin activate post-mirror
wp option update blog_public 0
wp option update pmir_author 1
wp option update pmir_organization "${ORGANIZATION_URN:-urn:li:organization:123456}"
wp option update pmir_token_hash "$(printf %s "$MIRROR_TOKEN" | sha256sum | cut -d' ' -f1)" >/dev/null
echo "Site: http://$SITE_HOST:$LAB_PORT  (login: tester, password in lab/.env)"
