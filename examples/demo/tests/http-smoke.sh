#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."
export APP_SECRET="$(php -r 'echo bin2hex(random_bytes(32));')"
export DEMO_PASSWORD="$(php -r 'echo bin2hex(random_bytes(16));')"

# CI and manual checks must use a fresh, disposable checkout; never reset existing data.
if [[ -e var/demo.sqlite ]]; then
    echo "Refusing to overwrite an existing demo database." >&2
    exit 1
fi
php bin/console demo:seed --no-interaction
php bin/console assets:install public --no-interaction
php bin/console lint:container
php bin/console lint:twig templates

work="$(mktemp -d)"
base="http://127.0.0.1:8089"
php -S 127.0.0.1:8089 -t public > "$work/server.log" 2>&1 &
server=$!
cleanup() {
    kill "$server" 2>/dev/null || true
    if [[ -f "$work/server.log" ]]; then tail -n 25 "$work/server.log"; fi
    rm -rf -- "$work"
}
trap cleanup EXIT

for attempt in $(seq 1 30); do
    if curl --silent --fail "$base/login" > /dev/null; then break; fi
    sleep 1
done

status() { curl --silent --show-error --output /dev/null --write-out '%{http_code}' "$@"; }
[[ "$(status "$base/admin/users")" == 302 ]]
[[ "$(status "$base/bundles/novorausercenter/user-center.css")" == 200 ]]

login() {
    local email="$1" jar="$2" token
    curl --silent --show-error --fail --cookie-jar "$jar" "$base/login" > "$work/login.html"
    token="$(php -r '$dom=new DOMDocument(); @$dom->loadHTML(file_get_contents($argv[1])); $nodes=(new DOMXPath($dom))->query("//input[@name=\"_csrf_token\"]"); if(!$nodes || !$nodes->length){exit(1);} echo $nodes->item(0)->getAttribute("value");' "$work/login.html")"
    [[ -n "$token" ]]
    [[ "$(status --cookie "$jar" --cookie-jar "$jar" --data-urlencode "_username=$email" --data-urlencode "_password=$DEMO_PASSWORD" --data-urlencode "_csrf_token=$token" "$base/login")" == 302 ]]
}

login viewer@example.test "$work/viewer.cookies"
[[ "$(status --cookie "$work/viewer.cookies" "$base/admin/users")" == 403 ]]
[[ "$(status --cookie "$work/viewer.cookies" "$base/admin/users/detail?id=1")" == 403 ]]

login admin@example.test "$work/admin.cookies"
curl --silent --show-error --fail --cookie "$work/admin.cookies" "$base/admin/users?q=Demo%20Administrator" > "$work/grid.html"
grep -q 'Demo Administrator' "$work/grid.html"
grep -q 'uc-avatar' "$work/grid.html"
grep -q 'demo.css' "$work/grid.html"
curl --silent --show-error --fail --cookie "$work/admin.cookies" "$base/admin/users/detail?id=1" > "$work/profile.html"
grep -q 'admin@example.test' "$work/profile.html"
grep -q 'Administration' "$work/profile.html"
! grep -q 'passwordHash' "$work/profile.html"
[[ "$(status --cookie "$work/admin.cookies" "$base/admin/users/detail?id=999")" == 404 ]]

echo "HTTP smoke passed: anonymous redirect, regular-user denial, real admin login, custom layout, search, profile, and missing user."
