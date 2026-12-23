#!/usr/bin/env bash
# Check from outside that the public address offers three endpoints and no more.
set -u
cd "$(dirname "$0")/../lab" || exit
set -a
# shellcheck source=/dev/null
. ./.env
set +a
HOST=${1:?public host name}; U=https://$HOST/wp-json/post-mirror/v1; bad=0
expect() { # wanted status, name, curl arguments
    local want=$1 name=$2 got; shift 2
    got=$(curl -s -m 15 -o /dev/null -w '%{http_code}' --path-as-is "$@")
    if [ "$got" = "$want" ]; then
        echo "ok   $got $name"
    else
        echo "FAIL $got (wanted $want) $name"
        bad=1
    fi
}
# The token goes through a file descriptor, never the process list.
auth() { local want=$1 name=$2; shift 2; expect "$want" "$name" -K <(printf 'header = "Authorization: Bearer %s"\n' "$MIRROR_TOKEN") "$@"; }
J="Content-Type: application/json"; E='{"results":{}}'; R="rest_route=/wp/v2/users"
auth 200 status "$U/status"
auth 200 prepare -H "$J" -d "$E" "$U/prepare"
auth 200 images -H "$J" -d "$E" "$U/images"
expect 401 "status without token" "$U/status"
expect 401 "prepare without token" -H "$J" -d "$E" "$U/prepare"
expect 401 "JSON body naming another route" -H "$J" -d '{"rest_route":"/wp/v2/users"}' "$U/prepare"
expect 404 "query rest_route" "$U/status?$R"
expect 404 "bare question mark" "$U/status?"
expect 404 "encoded question mark" "$U/status%3F$R"
expect 415 "form body" -d "$R" "$U/prepare"
expect 415 "multipart body" -F "$R" "$U/prepare"
expect 401 "form body on GET" -X GET -d "$R" "$U/status"
expect 404 "path climbing" "$U/status/../../../wp/v2/users"
expect 404 worker -X POST "$U/work"
for p in / /wp-login.php /wp-admin/ /xmlrpc.php /wp-cron.php /wp-json/ /wp-json/wp/v2/users /index.php "/?$R"; do
    expect 404 "$p" "https://$HOST$p"
done
exit $bad
