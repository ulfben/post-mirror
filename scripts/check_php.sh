#!/usr/bin/env bash
# Lint every PHP file on each requested PHP version.
set -euo pipefail
cd "$(dirname "$0")/.."
versions=("$@")
if [ "${#versions[@]}" -eq 0 ]; then
    versions=(8.1 8.2 8.3 8.4 8.5 8.6)
fi
for version in "${versions[@]}"; do
    echo "PHP $version"
    docker run --rm -v "$PWD:$PWD" -w "$PWD" "php:${version}-cli" sh -eu -c '
        count=0
        for file in $(find plugin/post-mirror tests -name "*.php" | sort); do
            if ! output=$(php -l "$file" 2>&1); then
                printf "%s\n" "$output" >&2
                exit 1
            fi
            count=$((count + 1))
        done
        echo "OK $count files on PHP $(php -r "echo PHP_VERSION;")"
    '
done
