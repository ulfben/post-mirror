#!/usr/bin/env bash
# Download and unpack WordPress for the fast PHPUnit suite.
set -euo pipefail
cd "$(dirname "$0")/.."

# The tests use this copy instead, so there is nothing to download.
if [ -n "${PMIR_WORDPRESS_DIR:-}" ]; then
    exit 0
fi

cache=.wp-cache
url=${PMIR_WORDPRESS_URL:-https://wordpress.org/latest.tar.gz}
root="$cache/wordpress"

if [ -f "$root/wp-includes/version.php" ]; then
    exit 0
fi

mkdir -p "$cache"
staging=$(mktemp -d "$cache/extract.XXXXXX")
trap 'rm -rf "$staging"' EXIT

archive="$staging/latest.tar.gz"
if command -v curl >/dev/null 2>&1; then
    curl -fsSL --retry 3 --max-time 120 -o "$archive" "$url"
elif command -v wget >/dev/null 2>&1; then
    wget -q -O "$archive" "$url"
else
    echo "Missing curl and wget; install one to download WordPress." >&2
    exit 1
fi

tar -xzf "$archive" -C "$staging"
if [ ! -f "$staging/wordpress/wp-includes/version.php" ]; then
    echo "The WordPress archive from $url did not contain wordpress/wp-includes/version.php" >&2
    exit 1
fi
rm -rf "$root"
mv "$staging/wordpress" "$root"
