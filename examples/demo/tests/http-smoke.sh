#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."
export NOVORA_DEMO_ORIGIN='https://accounts.example.test'
export NOVORA_DEMO_SENDER='recovery@example.test'
export APP_SECRET="$(php -r 'echo bin2hex(random_bytes(32));')"
export NOVORA_RECOVERY_OUTBOX_KEY="$(php -r 'echo base64_encode(random_bytes(32));')"
export DEMO_PASSWORD="$(php -r 'echo bin2hex(random_bytes(16));')"

# CI and manual checks must use a fresh, disposable checkout; never reset existing data.
if [[ -e var/demo.sqlite || -e var/activity.sqlite ]]; then
    echo "Refusing to overwrite an existing demo database." >&2
    exit 1
fi
php bin/console demo:seed --no-interaction
php bin/console messenger:setup-transports --no-interaction
php bin/console novora:recovery:outbox install --no-interaction
php bin/console novora:recovery:outbox install --no-interaction
php bin/console demo:verify-recovery-atomicity token --no-interaction
php bin/console demo:verify-recovery-atomicity outbox --no-interaction
for scenario in direct actor-revoked target-promoted protected-admin invalid-roles invalid-create weak-password; do
    php bin/console demo:verify-lifecycle-command "$scenario" --no-interaction
done
php bin/console novora:activity:maintenance install --no-interaction
php bin/console novora:activity:maintenance install --no-interaction
php bin/console novora:sessions:maintenance install --no-interaction
php bin/console novora:sessions:maintenance install --no-interaction
php bin/console novora:risk:maintenance install --no-interaction
php bin/console novora:risk:maintenance install --no-interaction
php bin/console assets:install public --no-interaction
php bin/console lint:container
php bin/console lint:twig templates

work="$(mktemp -d)"
base="http://127.0.0.1:8089"
php -S 127.0.0.1:8089 -t public > "$work/server.log" 2>&1 &
server=$!
cleanup() {
    kill "$server" 2>/dev/null || true
    if [[ -f "$work/server.log" ]]; then tail -n 25 "$work/server.log" | sed -E 's/([?&]token=)[A-Za-z0-9]{40}/\1[redacted]/g'; fi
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
    local email="$1" jar="$2" expected="${3:-302}" token agent
    agent="$(printenv DEMO_AGENT || printf 'NovoraSmoke/1.0')"
    curl --silent --show-error --fail --cookie-jar "$jar" "$base/login" > "$work/login.html"
    token="$(php -r '$dom=new DOMDocument(); @$dom->loadHTML(file_get_contents($argv[1])); $nodes=(new DOMXPath($dom))->query("//input[@name=\"_csrf_token\"]"); if(!$nodes || !$nodes->length){exit(1);} echo $nodes->item(0)->getAttribute("value");' "$work/login.html")"
    [[ -n "$token" ]]
    [[ "$(status --user-agent "$agent" --cookie "$jar" --cookie-jar "$jar" --data-urlencode "_username=$email" --data-urlencode "_password=$DEMO_PASSWORD" --data-urlencode "_csrf_token=$token" "$base/login")" == "$expected" ]]
}

# A valid password with an invalid CSRF token must not authenticate.
curl --silent --show-error --fail --cookie-jar "$work/rejected.cookies" "$base/login" > /dev/null
[[ "$(status --cookie "$work/rejected.cookies" --cookie-jar "$work/rejected.cookies" --data-urlencode "_username=admin@example.test" --data-urlencode "_password=$DEMO_PASSWORD" --data-urlencode "_csrf_token=invalid" "$base/login")" == 302 ]]
[[ "$(status --cookie "$work/rejected.cookies" "$base/admin/users")" == 302 ]]

login viewer@example.test "$work/viewer.cookies"
[[ "$(status --cookie "$work/viewer.cookies" "$base/admin/users")" == 403 ]]
[[ "$(status --cookie "$work/viewer.cookies" "$base/admin/users/detail?id=1")" == 403 ]]
curl --silent --show-error --cookie "$work/viewer.cookies" --dump-header "$work/private-error.headers" --output /dev/null "$base/admin/users/detail?id=1"
grep -Ei '^Cache-Control:.*no-store' "$work/private-error.headers" >/dev/null
grep -Ei '^Cache-Control:.*private' "$work/private-error.headers" >/dev/null
grep -Ei '^Referrer-Policy: no-referrer' "$work/private-error.headers" >/dev/null

login admin@example.test "$work/admin.cookies"
curl --silent --show-error --fail --cookie "$work/admin.cookies" "$base/admin/users?q=Demo%20Administrator" > "$work/grid.html"
grep -q 'Demo Administrator' "$work/grid.html"
grep -q 'uc-avatar' "$work/grid.html"
grep -q 'uc-presence-online' "$work/grid.html"
grep -q 'Last activity (UTC)' "$work/grid.html"
grep -q 'demo.css' "$work/grid.html"
curl --silent --show-error --fail --cookie "$work/admin.cookies" "$base/admin/users/detail?id=1" > "$work/profile.html"
grep -q 'admin@example.test' "$work/profile.html"
grep -q 'Administration' "$work/profile.html"
grep -q 'Successful login' "$work/profile.html"
grep -q 'Security activity' "$work/profile.html"
if grep -q 'passwordHash' "$work/profile.html"; then
    echo "Credential field exposed in the profile." >&2
    exit 1
fi
[[ "$(status --cookie "$work/admin.cookies" "$base/admin/users/detail?id=999")" == 404 ]]

curl --silent --show-error --fail --cookie "$work/admin.cookies" "$base/admin/users?status=disabled&sort=email&direction=asc" > "$work/disabled.html"
grep -q 'account05@example.test' "$work/disabled.html"
grep -q 'uc-status-disabled' "$work/disabled.html"
curl --silent --show-error --fail --cookie "$work/admin.cookies" "$base/admin/users?page=2" > "$work/page2.html"
grep -q 'Page 2 of 4' "$work/page2.html"

# Extract the exact form field by its form action, even when logout is also present.
form_field() {
    php -r '$dom=new DOMDocument(); @$dom->loadHTML(file_get_contents($argv[1])); $xpath=new DOMXPath($dom); foreach($xpath->query("//form") as $form){if(!str_contains($form->getAttribute("action"),$argv[2]))continue; foreach($xpath->query(".//input",$form) as $input){if($input->getAttribute("name")===$argv[3]){echo $input->getAttribute("value");exit;}}}exit(1);' "$1" "$2" "$3"
}
echo "Checking edit authorization and form validation."
# A directory-only administrator must not see the activity panel.
login directory@example.test "$work/directory.cookies"
curl --silent --show-error --fail --cookie "$work/directory.cookies" "$base/admin/users/detail?id=2" > "$work/directory-profile.html"
if grep -q 'Security activity' "$work/directory-profile.html"; then
    echo "Activity exposed without its dedicated permission." >&2
    exit 1
fi

failure() {
    local email="$1" token
    curl --silent --show-error --fail --cookie-jar "$work/failure.cookies" "$base/login" > "$work/failure.html"
    token="$(form_field "$work/failure.html" '/login' '_csrf_token')"
    [[ "$(status --cookie "$work/failure.cookies" --cookie-jar "$work/failure.cookies" --data-urlencode "_username=$email" --data-urlencode '_password=deliberately-invalid-password' --data-urlencode "_csrf_token=$token" "$base/login")" == 302 ]]
}
failure viewer@example.test
failure unknown@example.test
curl --silent --show-error --fail --cookie "$work/admin.cookies" "$base/admin/users/detail?id=2" > "$work/activity-profile.html"
grep -q 'Successful login' "$work/activity-profile.html"
grep -q 'Failed login' "$work/activity-profile.html"
grep -q 'uc-presence-online' "$work/activity-profile.html"
php -r '$db = new PDO("sqlite:var/activity.sqlite"); $stmt = $db->prepare("SELECT COUNT(*) FROM novora_uc_activity WHERE event_type = ? AND subject_key = ?"); $stmt->execute(["login_failed", hash("sha256", "2")]); if ((int) $stmt->fetchColumn() !== 1) exit(1);'

edit="$base/admin/users/edit?id=2"
[[ "$(status --cookie "$work/viewer.cookies" "$edit")" == 403 ]]
[[ "$(status --cookie "$work/admin.cookies" "$base/admin/users/edit?id=1")" == 403 ]]
curl --silent --show-error --fail --cookie "$work/admin.cookies" "$edit" > "$work/edit.html"
edit_token="$(form_field "$work/edit.html" '/users/edit' '_novora_edit_csrf')"
form_token="$(form_field "$work/edit.html" '/users/edit' 'profile[_token]')"
[[ -n "$edit_token" && -n "$form_token" ]]
[[ "$(status --cookie "$work/admin.cookies" --data-urlencode '_novora_edit_csrf=invalid' --data-urlencode "profile[_token]=$form_token" --data-urlencode 'profile[displayName]=Invalid CSRF' --data-urlencode 'profile[department]=Operations' "$edit")" == 403 ]]
[[ "$(status --cookie "$work/admin.cookies" --data-urlencode "_novora_edit_csrf=$edit_token" --data-urlencode "profile[_token]=$form_token" --data-urlencode 'profile[displayName]=Role Injection' --data-urlencode 'profile[department]=Operations' --data-urlencode 'profile[roles][]=ROLE_ADMIN' "$edit")" == 422 ]]
[[ "$(status --cookie "$work/admin.cookies" --data-urlencode "_novora_edit_csrf=$edit_token" --data-urlencode "profile[_token]=$form_token" --data-urlencode 'profile[displayName]=' --data-urlencode 'profile[department]=Operations' "$edit")" == 422 ]]
curl --silent --show-error --fail --cookie "$work/admin.cookies" "$base/admin/users/detail?id=2" > "$work/before-edit.html"
grep -q 'Demo Viewer' "$work/before-edit.html"
[[ "$(status --cookie "$work/admin.cookies" --data-urlencode "_novora_edit_csrf=$edit_token" --data-urlencode "profile[_token]=$form_token" --data-urlencode 'profile[displayName]=Updated Viewer' --data-urlencode 'profile[department]=Engineering' "$edit")" == 303 ]]
curl --silent --show-error --fail --cookie "$work/admin.cookies" "$base/admin/users/detail?id=2" > "$work/edited.html"
grep -q 'Updated Viewer' "$work/edited.html"
grep -q 'Engineering' "$work/edited.html"
[[ "$(status --cookie "$work/viewer.cookies" "$base/admin/users")" == 403 ]]

if php -r 'require "vendor/autoload.php"; exit(\Symfony\Component\HttpKernel\Kernel::VERSION_ID >= 80200 ? 0 : 1);'; then
    echo "Checking native impersonation and CSRF protection."
    switch="$base/admin/users/switch"
    switch_token="$(form_field "$work/edited.html" '/users/switch' '_csrf_token')"
    [[ -n "$switch_token" ]]
    [[ "$(status --cookie "$work/admin.cookies" "$switch?_novora_switch_user=viewer@example.test")" == 405 ]]
    [[ "$(status --cookie "$work/admin.cookies" --data-urlencode '_novora_switch_user=viewer@example.test' --data-urlencode '_csrf_token=invalid' "$switch")" == 403 ]]
    [[ "$(status --cookie "$work/admin.cookies" --data-urlencode '_novora_switch_user=viewer@example.test' --data-urlencode "_csrf_token=$switch_token" --data-urlencode '_target_path=https://example.test' "$switch")" == 400 ]]
    [[ "$(status --cookie "$work/admin.cookies" --data-urlencode '_novora_switch_user=admin@example.test' --data-urlencode "_csrf_token=$switch_token" "$switch")" == 403 ]]
    [[ "$(status --cookie "$work/admin.cookies" --data-urlencode '_novora_switch_user=account05@example.test' --data-urlencode "_csrf_token=$switch_token" "$switch")" == 403 ]]
    [[ "$(status --cookie "$work/admin.cookies" --cookie-jar "$work/admin.cookies" --data-urlencode '_novora_switch_user=viewer@example.test' --data-urlencode "_csrf_token=$switch_token" "$switch")" == 302 ]]
    curl --silent --show-error --fail --cookie "$work/admin.cookies" --cookie-jar "$work/admin.cookies" "$base/account" > "$work/impersonated.html"
    grep -q 'You are impersonating viewer@example.test.' "$work/impersonated.html"
    [[ "$(status --cookie "$work/admin.cookies" "$base/admin/security")" == 403 ]]
    [[ "$(status --cookie "$work/admin.cookies" "$base/admin/users")" == 403 ]]
    [[ "$(status --cookie "$work/admin.cookies" "$edit")" == 403 ]]
    [[ "$(status --cookie "$work/admin.cookies" "$base/account/password")" == 403 ]]
    [[ "$(status --cookie "$work/admin.cookies" "$base/account/avatar")" == 403 ]]
    [[ "$(status --cookie "$work/admin.cookies" "$base/account/avatar/image")" == 403 ]]
    exit_token="$(form_field "$work/impersonated.html" '/users/switch' '_csrf_token')"
    [[ -n "$exit_token" ]]
    [[ "$(status --cookie "$work/admin.cookies" --data-urlencode '_novora_switch_user=_exit' --data-urlencode '_csrf_token=invalid' "$switch")" == 403 ]]
    [[ "$(status --cookie "$work/admin.cookies" --cookie-jar "$work/admin.cookies" --data-urlencode '_novora_switch_user=_exit' --data-urlencode "_csrf_token=$exit_token" "$switch")" == 302 ]]
    [[ "$(status --cookie "$work/admin.cookies" "$base/admin/users")" == 200 ]]
    curl --silent --show-error --fail --cookie "$work/admin.cookies" "$base/admin/users/detail?id=2" > "$work/activity-switch.html"
    grep -q 'Impersonation started' "$work/activity-switch.html"
    grep -q 'Impersonation ended' "$work/activity-switch.html"
    grep -q 'Actor ID: 1' "$work/activity-switch.html"
    echo "Native impersonation and exit passed."
else
    [[ "$(status --cookie "$work/admin.cookies" --data-urlencode '_novora_switch_user=viewer@example.test' "$base/admin/users/switch")" == 404 ]]
    if grep -q '_novora_switch_user' "$work/edited.html"; then exit 1; fi
    echo "Impersonation remains unavailable before Symfony 8.2."
fi

curl --silent --show-error --fail --cookie "$work/admin.cookies" "$base/admin/users/detail?id=1" > "$work/profile.html"
logout_token="$(php -r '$dom=new DOMDocument(); @$dom->loadHTML(file_get_contents($argv[1])); $nodes=(new DOMXPath($dom))->query("//input[@name=\"_csrf_token\"]"); if(!$nodes || !$nodes->length){exit(1);} echo $nodes->item(0)->getAttribute("value");' "$work/profile.html")"
[[ -n "$logout_token" ]]
[[ "$(status --cookie "$work/admin.cookies" --cookie-jar "$work/admin.cookies" --data-urlencode "_csrf_token=$logout_token" "$base/logout")" == 302 ]]
[[ "$(status --cookie "$work/admin.cookies" "$base/admin/users")" == 302 ]]

php -r '$db = new PDO("sqlite:var/activity.sqlite"); $stmt = $db->prepare("SELECT COUNT(*) FROM novora_uc_activity WHERE event_type = ? AND subject_key = ?"); $stmt->execute(["logout", hash("sha256", "1")]); if ((int) $stmt->fetchColumn() !== 1) exit(1); $stmt->execute(["login_failed", hash("sha256", "unknown@example.test")]); if ((int) $stmt->fetchColumn() !== 0) exit(1);'
echo "Checking private avatar upload, retrieval and removal."
avatar_url="$base/account/avatar"
[[ "$(status "$avatar_url")" == 302 ]]
[[ "$(status --cookie "$work/viewer.cookies" "$base/admin/users/avatar/image?id=1")" == 403 ]]
curl --silent --show-error --fail --cookie "$work/viewer.cookies" --cookie-jar "$work/viewer.cookies" "$avatar_url" > "$work/avatar.html"
avatar_token="$(form_field "$work/avatar.html" '/account/avatar' '_csrf_token')"
[[ -n "$avatar_token" ]]
php -r '$im=imagecreatetruecolor(400,200); imagefill($im,0,0,imagecolorallocate($im,12,100,180)); imagejpeg($im,$argv[1]);' "$work/avatar.jpg"
printf '<svg xmlns="http://www.w3.org/2000/svg"></svg>' > "$work/avatar.svg"
[[ "$(status --cookie "$work/viewer.cookies" --form '_csrf_token=invalid' --form 'operation=upload' --form "avatar=@$work/avatar.jpg" "$avatar_url")" == 403 ]]
[[ "$(status --cookie "$work/viewer.cookies" --form "_csrf_token=$avatar_token" --form 'operation=upload' --form "avatar=@$work/avatar.svg;type=image/jpeg" "$avatar_url")" == 422 ]]
[[ "$(status --cookie "$work/viewer.cookies" --form "_csrf_token=$avatar_token" --form 'operation=upload' --form 'id=1' --form "avatar=@$work/avatar.jpg" "$avatar_url")" == 400 ]]
[[ "$(status --cookie "$work/viewer.cookies" --form "_csrf_token=$avatar_token" --form 'operation=upload' --form "avatar=@$work/avatar.jpg" "$avatar_url")" == 303 ]]
curl --silent --show-error --fail --cookie "$work/viewer.cookies" --dump-header "$work/avatar.headers" "$base/account/avatar/image" > "$work/normalized.png"
grep -qi '^Content-Type: image/png' "$work/avatar.headers"
grep -qi '^Cache-Control:.*no-store' "$work/avatar.headers"
php -r '$i=getimagesize($argv[1]); if (!$i || $i[0]!==256 || $i[1]!==256 || $i[2]!==IMAGETYPE_PNG) exit(1);' "$work/normalized.png"
login admin@example.test "$work/avatar-admin.cookies"
curl --silent --show-error --fail --cookie "$work/avatar-admin.cookies" "$base/admin/users/avatar/image?id=2" > "$work/admin-avatar.png"
cmp "$work/normalized.png" "$work/admin-avatar.png"
[[ "$(status --cookie "$work/avatar-admin.cookies" "$base/admin/users/avatar/image?id=1")" == 404 ]]
curl --silent --show-error --fail --cookie "$work/avatar-admin.cookies" "$base/admin/users/detail?id=2" > "$work/avatar-profile.html"
grep -q 'users/avatar/image?id=2' "$work/avatar-profile.html"
[[ "$(status --cookie "$work/viewer.cookies" --data-urlencode "_csrf_token=$avatar_token" --data-urlencode 'operation=remove' "$avatar_url")" == 303 ]]
[[ "$(status --cookie "$work/viewer.cookies" "$base/account/avatar/image")" == 404 ]]
[[ "$(status --cookie "$work/avatar-admin.cookies" "$base/admin/users/avatar/image?id=2")" == 404 ]]
# Five submissions have consumed tokens. Five more removals reach the limit.
for attempt in $(seq 1 5); do
    [[ "$(status --cookie "$work/viewer.cookies" --data-urlencode "_csrf_token=$avatar_token" --data-urlencode 'operation=remove' "$avatar_url")" == 303 ]]
done
[[ "$(status --cookie "$work/viewer.cookies" --data-urlencode "_csrf_token=$avatar_token" --data-urlencode 'operation=remove' "$avatar_url")" == 429 ]]

echo "Checking password change authorization, policy and persistence."
password_url="$base/account/password"
[[ "$(status "$password_url")" == 302 ]]
curl --silent --show-error --fail --cookie "$work/viewer.cookies" --cookie-jar "$work/viewer.cookies" "$password_url" > "$work/password.html"
password_token="$(form_field "$work/password.html" '/account/password' 'password[_token]')"
[[ -n "$password_token" ]]
new_password="$(php -r 'echo bin2hex(random_bytes(16));')"

change_password() {
    local token="$1" current="$2" first="$3" second="$4"
    curl --silent --show-error --output "$work/password-response.html" --write-out '%{http_code}' --cookie "$work/viewer.cookies" --cookie-jar "$work/viewer.cookies" \
        --data-urlencode "password[_token]=$token" \
        --data-urlencode "password[current]=$current" \
        --data-urlencode "password[new][first]=$first" \
        --data-urlencode "password[new][second]=$second" "$password_url"
}
[[ "$(change_password invalid "$DEMO_PASSWORD" "$new_password" "$new_password")" == 403 ]]
[[ "$(change_password "$password_token" "$DEMO_PASSWORD" "$new_password" 'mismatch')" == 422 ]]
if grep -Fq "$new_password" "$work/password-response.html" || grep -Fq "$DEMO_PASSWORD" "$work/password-response.html"; then
    echo "Credential reflected in invalid password form." >&2
    exit 1
fi
[[ "$(change_password "$password_token" "$DEMO_PASSWORD" 'short' 'short')" == 422 ]]
[[ "$(change_password "$password_token" 'wrong-current-password' "$new_password" "$new_password")" == 422 ]]
[[ "$(change_password "$password_token" "$DEMO_PASSWORD" "$DEMO_PASSWORD" "$DEMO_PASSWORD")" == 422 ]]
[[ "$(change_password "$password_token" "$DEMO_PASSWORD" "$new_password" "$new_password")" == 303 ]]
[[ "$(status --cookie "$work/viewer.cookies" "$base/account")" == 302 ]]

# Old password must fail; the new one must authenticate.
login viewer@example.test "$work/old-password.cookies"
[[ "$(status --cookie "$work/old-password.cookies" "$base/account")" == 302 ]]
DEMO_PASSWORD="$new_password" login viewer@example.test "$work/viewer.cookies"
[[ "$(status --cookie "$work/viewer.cookies" "$base/account")" == 200 ]]
curl --silent --show-error --fail --cookie "$work/viewer.cookies" --cookie-jar "$work/viewer.cookies" "$password_url" > "$work/password-new.html"
password_token="$(form_field "$work/password-new.html" '/account/password' 'password[_token]')"
[[ "$(change_password "$password_token" "$new_password" "$new_password" "$new_password")" == 429 ]]

# The administrator can see the successful change, not the submitted values.
login admin@example.test "$work/admin.cookies"
curl --silent --show-error --fail --cookie "$work/admin.cookies" "$base/admin/users/detail?id=2" > "$work/password-profile.html"
grep -q 'Last observed password change (UTC)' "$work/password-profile.html"
grep -q 'Password changed' "$work/password-profile.html"
if grep -Fq "$new_password" "$work/password-profile.html" || grep -Fq "$DEMO_PASSWORD" "$work/password-profile.html"; then
    echo "Credential exposed in profile." >&2
    exit 1
fi
php -r '$db = new PDO("sqlite:var/activity.sqlite"); $stmt = $db->prepare("SELECT COUNT(*) FROM novora_uc_activity WHERE event_type = ? AND subject_key = ?"); $stmt->execute(["password_changed", hash("sha256", "2")]); if ((int) $stmt->fetchColumn() !== 1) exit(1);'
previous_viewer_password="$new_password"
unset new_password

echo "Checking lifecycle permissions, creation, role assignment and account status."
create="$base/admin/users/lifecycle/create"
[[ "$(status "$create")" == 302 ]]
[[ "$(status --cookie "$work/viewer.cookies" "$create")" == 403 ]]
[[ "$(status --cookie "$work/directory.cookies" "$create")" == 403 ]]
for protected_id in 1 3; do
    for operation in roles disable delete; do
        [[ "$(status --cookie "$work/admin.cookies" "$base/admin/users/lifecycle/$operation?id=$protected_id")" == 403 ]]
    done
done
curl --silent --show-error --fail --cookie "$work/admin.cookies" --cookie-jar "$work/admin.cookies" "$create" > "$work/create.html"
create_token="$(form_field "$work/create.html" '/users/lifecycle/create' '_novora_lifecycle_csrf')"
create_form_token="$(form_field "$work/create.html" '/users/lifecycle/create' 'lifecycle[_token]')"
[[ -n "$create_token" && -n "$create_form_token" ]]
lifecycle_password="$(php -r 'echo bin2hex(random_bytes(16));')"

create_account() {
    local token="$1" password="$2" email="$3"
    shift 3
    curl --silent --show-error --output "$work/create-response.html" --write-out '%{http_code}' \
        --cookie "$work/admin.cookies" --cookie-jar "$work/admin.cookies" \
        --data-urlencode "_novora_lifecycle_csrf=$token" \
        --data-urlencode "lifecycle[_token]=$create_form_token" \
        --data-urlencode "lifecycle[email]=$email" \
        --data-urlencode 'lifecycle[displayName]=Lifecycle Fixture' \
        --data-urlencode 'lifecycle[department]=Engineering' \
        --data-urlencode "lifecycle[plainPassword][first]=$password" \
        --data-urlencode "lifecycle[plainPassword][second]=$password" "$@" "$create"
}
[[ "$(create_account invalid "$lifecycle_password" created@example.test)" == 403 ]]
[[ "$(create_account "$create_token" 'short' created@example.test)" == 422 ]]
[[ "$(create_account "$create_token" "$lifecycle_password" created@example.test --data-urlencode 'lifecycle[roles][]=ROLE_USER_CENTER_ADMIN')" == 422 ]]
if grep -Fq "$lifecycle_password" "$work/create-response.html"; then
    echo "Credential reflected in invalid lifecycle form." >&2
    exit 1
fi
[[ "$(create_account "$create_token" "$lifecycle_password" created@example.test)" == 303 ]]
[[ "$(create_account "$create_token" "$lifecycle_password" created@example.test)" == 409 ]]
created_id="$(php -r '$db=new PDO("sqlite:var/demo.sqlite"); $id=$db->query("SELECT id FROM demo_accounts WHERE email = '\''created@example.test'\''")->fetchColumn(); if (!$id) exit(1); echo $id;')"
[[ "$created_id" == 39 ]]
curl --silent --show-error --fail --cookie "$work/admin.cookies" "$base/admin/users/detail?id=$created_id" > "$work/created.html"
grep -q 'Lifecycle Fixture' "$work/created.html"
grep -q 'Account created' "$work/created.html"
grep -q 'uc-status-disabled' "$work/created.html"
DEMO_PASSWORD="$lifecycle_password" login created@example.test "$work/created.cookies"
[[ "$(status --cookie "$work/created.cookies" "$base/account")" == 302 ]]

lifecycle_tokens() {
    local url="$1"
    curl --silent --show-error --fail --cookie "$work/admin.cookies" --cookie-jar "$work/admin.cookies" "$url" > "$work/lifecycle.html"
    action_token="$(form_field "$work/lifecycle.html" '/users/lifecycle/' '_novora_lifecycle_csrf')"
    action_form_token="$(form_field "$work/lifecycle.html" '/users/lifecycle/' 'lifecycle[_token]')"
    [[ -n "$action_token" && -n "$action_form_token" ]]
}
lifecycle_post() {
    local url="$1"
    shift
    status --cookie "$work/admin.cookies" --cookie-jar "$work/admin.cookies" \
        --data-urlencode "_novora_lifecycle_csrf=$action_token" \
        --data-urlencode "lifecycle[_token]=$action_form_token" "$@" "$url"
}
enable="$base/admin/users/lifecycle/enable?id=$created_id"
lifecycle_tokens "$enable"
[[ "$(lifecycle_post "$enable" --data-urlencode 'lifecycle[enabled]=true')" == 422 ]]
[[ "$(lifecycle_post "$enable")" == 303 ]]
DEMO_PASSWORD="$lifecycle_password" login created@example.test "$work/created.cookies"
[[ "$(status --cookie "$work/created.cookies" "$base/account")" == 200 ]]

roles="$base/admin/users/lifecycle/roles?id=$created_id"
lifecycle_tokens "$roles"
[[ "$(lifecycle_post "$base/admin/users/lifecycle/roles?id=2" --data-urlencode 'lifecycle[roles][]=ROLE_DEMO_REPORTS')" == 403 ]]
[[ "$(lifecycle_post "$roles" --data-urlencode 'lifecycle[roles][]=ROLE_USER_CENTER_ADMIN')" == 422 ]]
[[ "$(lifecycle_post "$roles" --data-urlencode 'lifecycle[roles][]=ROLE_DEMO_REPORTS')" == 303 ]]
[[ "$(status --cookie "$work/created.cookies" "$base/account")" == 302 ]]
DEMO_PASSWORD="$lifecycle_password" login created@example.test "$work/created.cookies"
[[ "$(status --cookie "$work/created.cookies" "$base/account")" == 200 ]]
[[ "$(status --cookie "$work/created.cookies" "$base/admin/users")" == 403 ]]
[[ "$(status --cookie "$work/admin.cookies" "$base/admin/users/lifecycle/delete?id=$created_id")" == 403 ]]

disable="$base/admin/users/lifecycle/disable?id=$created_id"
lifecycle_tokens "$disable"
[[ "$(lifecycle_post "$disable")" == 303 ]]
[[ "$(status --cookie "$work/created.cookies" "$base/account")" == 302 ]]
DEMO_PASSWORD="$lifecycle_password" login created@example.test "$work/created.cookies"
[[ "$(status --cookie "$work/created.cookies" "$base/account")" == 302 ]]
curl --silent --show-error --fail --cookie "$work/admin.cookies" "$base/admin/users/detail?id=$created_id" > "$work/disabled-created.html"
grep -q 'Account disabled' "$work/disabled-created.html"
grep -q 'Roles changed' "$work/disabled-created.html"
grep -q 'ROLE_DEMO_REPORTS' "$work/disabled-created.html"

delete="$base/admin/users/lifecycle/delete?id=$created_id"
lifecycle_tokens "$delete"
[[ "$(lifecycle_post "$delete")" == 422 ]]
[[ "$(status --cookie "$work/admin.cookies" "$base/admin/users/detail?id=$created_id")" == 200 ]]
[[ "$(lifecycle_post "$delete" --data-urlencode 'confirm_delete=yes')" == 303 ]]
[[ "$(status --cookie "$work/admin.cookies" "$base/admin/users/detail?id=$created_id")" == 404 ]]
php -r '$db = new PDO("sqlite:var/activity.sqlite"); $stmt = $db->prepare("SELECT event_type FROM novora_uc_activity WHERE subject_key = ? AND actor_id = ?"); $stmt->execute([hash("sha256", $argv[1]), "1"]); $types=$stmt->fetchAll(PDO::FETCH_COLUMN); sort($types); if ($types !== ["account_created","account_deleted","account_disabled","account_enabled","roles_changed"]) exit(1);' "$created_id"
[[ "$(create_account "$create_token" "$lifecycle_password" created@example.test)" == 303 ]]
[[ "$(status --cookie "$work/admin.cookies" "$base/admin/users/detail?id=40")" == 200 ]]
unset lifecycle_password

echo "Checking asynchronous password recovery and single-use token lifecycle."
recovery="$base/reset-password/request"
[[ "$(status --cookie "$work/viewer.cookies" "$recovery")" == 403 ]]
[[ "$(status "$base/reset-password/complete")" == 400 ]]
curl --silent --show-error --fail --cookie-jar "$work/recovery.cookies" "$recovery" > "$work/recovery.html"
recovery_token="$(form_field "$work/recovery.html" '/reset-password/request' 'recovery_request[_token]')"
[[ -n "$recovery_token" ]]
request_reset() {
    curl --silent --show-error --output /dev/null --dump-header "$work/recovery.headers" --write-out '%{http_code}' \
        --cookie "$work/recovery.cookies" --cookie-jar "$work/recovery.cookies" \
        --data-urlencode "recovery_request[_token]=$1" \
        --data-urlencode "recovery_request[identifier]=$2" "$recovery"
}
[[ "$(request_reset invalid viewer@example.test)" == 403 ]]
for identifier in viewer@example.test unknown@example.test viewer@example.test admin@example.test; do
    [[ "$(request_reset "$recovery_token" "$identifier")" == 303 ]]
    grep -qi '^Location: /reset-password/check-email' "$work/recovery.headers"
done
curl --silent --show-error --fail --cookie "$work/recovery.cookies" "$base/reset-password/check-email" > "$work/recovery-check.html"
grep -q 'If the account is eligible' "$work/recovery-check.html"
[[ ! -d var/mailbox ]]
php -r '$db=new PDO("sqlite:var/demo.sqlite"); if((int)$db->query("SELECT COUNT(*) FROM demo_reset_requests")->fetchColumn()!==0) exit(1); if((int)$db->query("SELECT COUNT(*) FROM messenger_messages")->fetchColumn()!==4) exit(1);'
php bin/console messenger:consume novora_recovery --limit=4 --time-limit=15 --no-interaction
[[ ! -d var/mailbox ]]
# The token and encrypted outbox payload must already be committed. Receipts
# for throttled or unknown/protected accounts carry no address or token.
sealed_before="$(php -r '$db=new PDO("sqlite:var/demo.sqlite"); if((int)$db->query("SELECT COUNT(*) FROM demo_reset_requests")->fetchColumn()!==1 || (int)$db->query("SELECT COUNT(*) FROM novora_uc_recovery_outbox")->fetchColumn()!==4)exit(1); $rows=$db->query("SELECT payload FROM novora_uc_recovery_outbox WHERE payload IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN); if(count($rows)!==1 || str_contains($rows[0],"@example.test"))exit(1); echo $rows[0];')"
if NOVORA_DEMO_FAIL_MAIL=1 php bin/console novora:recovery:outbox deliver --no-interaction; then
    echo "Expected the synthetic mail transport failure." >&2
    exit 1
fi
[[ ! -d var/mailbox ]]
sealed_after="$(php -r '$db=new PDO("sqlite:var/demo.sqlite"); if((int)$db->query("SELECT COUNT(*) FROM demo_reset_requests")->fetchColumn()!==1)exit(1); $row=$db->query("SELECT payload, attempts FROM novora_uc_recovery_outbox WHERE payload IS NOT NULL")->fetch(PDO::FETCH_ASSOC); if(!$row || (int)$row["attempts"]!==1)exit(1); echo $row["payload"];')"
[[ "$sealed_before" == "$sealed_after" ]]
# Advance the fixture's retry schedule without waiting or changing the clock.
php -r '$db=new PDO("sqlite:var/demo.sqlite"); if($db->exec("UPDATE novora_uc_recovery_outbox SET available_at=0 WHERE payload IS NOT NULL")!==1)exit(1);'
php bin/console novora:recovery:outbox deliver --no-interaction
[[ "$(find var/mailbox -type f | wc -l)" -eq 1 ]]
php -r '$db=new PDO("sqlite:var/demo.sqlite"); if((int)$db->query("SELECT COUNT(*) FROM demo_reset_requests")->fetchColumn()!==1 || (int)$db->query("SELECT COUNT(*) FROM novora_uc_recovery_outbox WHERE payload IS NOT NULL")->fetchColumn()!==0)exit(1);'
first_message="$(find var/mailbox -type f -print -quit)"
mail_token() {
    php -r '$m=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR); if($m["from"]!=="recovery@example.test" || $m["to"]!=="viewer@example.test" || !preg_match("~https://accounts\.example\.test/reset-password/verify\?token=([A-Za-z0-9]{40})~",$m["text"],$matches) || !str_contains($m["html"],$matches[0])) exit(1); echo $matches[1];' "$1"
}
first_token="$(mail_token "$first_message")"
# Verify the delivered link is precisely the one committed before the failure.
NOVORA_TEST_TOKEN="$first_token" NOVORA_TEST_SEALED="$sealed_before" php -r '$raw=base64_decode(getenv("NOVORA_TEST_SEALED"),true); $key=base64_decode(getenv("NOVORA_RECOVERY_OUTBOX_KEY"),true); $nonce=substr($raw,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES); $data=json_decode(sodium_crypto_secretbox_open(substr($raw,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),$nonce,$key),true,512,JSON_THROW_ON_ERROR); if($data["token"]!==getenv("NOVORA_TEST_TOKEN") || $data["email"]!=="viewer@example.test")exit(1);'
unset sealed_before sealed_after
NOVORA_TEST_TOKEN="$first_token" php -r '$db=new PDO("sqlite:var/demo.sqlite"); $rows=$db->query("SELECT * FROM demo_reset_requests")->fetchAll(PDO::FETCH_ASSOC); if(count($rows)!==1 || str_contains(json_encode($rows),getenv("NOVORA_TEST_TOKEN"))) exit(1);'
verify_token() {
    local token="$1" jar="$2"
    [[ "$(curl --silent --show-error --output /dev/null --dump-header "$work/verify.headers" --write-out '%{http_code}' \
        --cookie "$jar" --cookie-jar "$jar" --get --data-urlencode "token=$token" "$base/reset-password/verify")" == 303 ]]
    grep -qi '^Location: /reset-password/complete' "$work/verify.headers"
    grep -qi '^Referrer-Policy: no-referrer' "$work/verify.headers"
}
complete="$base/reset-password/complete"
token_prefix="$(printf '%s' "$first_token" | cut -c1-39)"
tampered_token="$token_prefix"A
if [[ "$tampered_token" == "$first_token" ]]; then tampered_token="$token_prefix"B; fi
verify_token "$tampered_token" "$work/tampered.cookies"
[[ "$(status --cookie "$work/tampered.cookies" "$complete")" == 400 ]]
verify_token "$first_token" "$work/expired.cookies"
curl --silent --show-error --fail --cookie "$work/expired.cookies" --cookie-jar "$work/expired.cookies" "$complete" > "$work/expired.html"
expired_csrf="$(form_field "$work/expired.html" '/reset-password/complete' 'recovery_complete[_token]')"
[[ -n "$expired_csrf" ]]
if grep -Fq "$first_token" "$work/expired.html"; then
    echo "Reset token exposed in the form." >&2
    exit 1
fi
# Following the email link did not consume it. Expire the persisted request
# without sleeping or changing the production clock.
php -r '$db=new PDO("sqlite:var/demo.sqlite"); if($db->exec("UPDATE demo_reset_requests SET expires_at = '\''2000-01-01 00:00:00'\''")!==1) exit(1);'
reset_password="$(php -r 'echo bin2hex(random_bytes(16));')"
submit_reset() {
    local jar="$1" csrf="$2" first="$3" second="$4"
    curl --silent --show-error --output "$work/reset-response.html" --dump-header "$work/reset.headers" --write-out '%{http_code}' \
        --cookie "$jar" --cookie-jar "$jar" \
        --data-urlencode "recovery_complete[_token]=$csrf" \
        --data-urlencode "recovery_complete[new][first]=$first" \
        --data-urlencode "recovery_complete[new][second]=$second" "$complete"
}
[[ "$(submit_reset "$work/expired.cookies" "$expired_csrf" "$reset_password" "$reset_password")" == 400 ]]
[[ "$(request_reset "$recovery_token" viewer@example.test)" == 303 ]]
php bin/console messenger:consume novora_recovery --limit=1 --time-limit=15 --no-interaction
php bin/console novora:recovery:outbox deliver --no-interaction
[[ "$(find var/mailbox -type f | wc -l)" -eq 2 ]]
second_message="$(find var/mailbox -type f ! -path "$first_message" -print -quit)"
second_token="$(mail_token "$second_message")"
[[ "$second_token" != "$first_token" ]]
verify_token "$second_token" "$work/reset-a.cookies"
verify_token "$second_token" "$work/reset-b.cookies"
curl --silent --show-error --fail --cookie "$work/reset-a.cookies" --cookie-jar "$work/reset-a.cookies" "$complete" > "$work/reset-a.html"
curl --silent --show-error --fail --cookie "$work/reset-b.cookies" --cookie-jar "$work/reset-b.cookies" "$complete" > "$work/reset-b.html"
csrf_a="$(form_field "$work/reset-a.html" '/reset-password/complete' 'recovery_complete[_token]')"
csrf_b="$(form_field "$work/reset-b.html" '/reset-password/complete' 'recovery_complete[_token]')"
[[ -n "$csrf_a" && -n "$csrf_b" ]]
[[ "$(submit_reset "$work/reset-a.cookies" invalid "$reset_password" "$reset_password")" == 403 ]]
[[ "$(submit_reset "$work/reset-a.cookies" "$csrf_a" "$reset_password" mismatch)" == 422 ]]
if grep -Fq "$reset_password" "$work/reset-response.html"; then
    echo "Password exposed in a reset response." >&2
    exit 1
fi
[[ "$(submit_reset "$work/reset-a.cookies" "$csrf_a" short short)" == 422 ]]
[[ "$(submit_reset "$work/reset-a.cookies" "$csrf_a" "$reset_password" "$reset_password")" == 303 ]]
grep -qi '^Location: /login' "$work/reset.headers"
[[ "$(status --cookie "$work/reset-a.cookies" "$base/account")" == 302 ]]
[[ "$(submit_reset "$work/reset-b.cookies" "$csrf_b" "$reset_password" "$reset_password")" == 400 ]]
verify_token "$second_token" "$work/replay.cookies"
[[ "$(status --cookie "$work/replay.cookies" "$complete")" == 400 ]]
php -r '$db=new PDO("sqlite:var/demo.sqlite"); if((int)$db->query("SELECT COUNT(*) FROM demo_reset_requests")->fetchColumn()!==0) exit(1);'
# The existing authenticated viewer session must be rejected on refresh.
[[ "$(status --cookie "$work/viewer.cookies" "$base/account")" == 302 ]]
DEMO_PASSWORD="$previous_viewer_password" login viewer@example.test "$work/old-reset-password.cookies"
[[ "$(status --cookie "$work/old-reset-password.cookies" "$base/account")" == 302 ]]
DEMO_PASSWORD="$reset_password" login viewer@example.test "$work/new-reset-password.cookies"
[[ "$(status --cookie "$work/new-reset-password.cookies" "$base/account")" == 200 ]]
php -r '$db=new PDO("sqlite:var/activity.sqlite"); $stmt=$db->prepare("SELECT event_type, COUNT(*) FROM novora_uc_activity WHERE subject_key=? AND event_type LIKE '\''password_reset_%'\'' GROUP BY event_type"); $stmt->execute([hash("sha256","2")]); $counts=$stmt->fetchAll(PDO::FETCH_KEY_PAIR); if((int)($counts["password_reset_requested"]??0)!==3 || (int)($counts["password_reset_issued"]??0)!==2 || (int)($counts["password_reset_completed"]??0)!==1) exit(1);'
curl --silent --show-error --fail --cookie "$work/admin.cookies" "$base/admin/users/detail?id=2" > "$work/recovery-profile.html"
grep -q 'Password reset completed' "$work/recovery-profile.html"
if grep -Fq "$second_token" "$work/recovery-profile.html"; then exit 1; fi
# Six POSTs have consumed request-limiter tokens; reach the IP limit.
for attempt in $(seq 1 6); do
    [[ "$(request_reset "$recovery_token" "unknown$attempt@example.test")" == 303 ]]
done
[[ "$(request_reset "$recovery_token" final@example.test)" == 429 ]]
php bin/console messenger:consume novora_recovery --limit=6 --time-limit=15 --no-interaction
php bin/console novora:recovery:outbox deliver --no-interaction
[[ "$(find var/mailbox -type f | wc -l)" -eq 2 ]]
rm -- "$first_message" "$second_message"
echo "Checking managed browser sessions and enforcement across independent cookies."
own_sessions="$base/account/sessions"
managed_viewer="$base/admin/users/sessions?id=2"
[[ "$(status "$own_sessions")" == 302 ]]
[[ "$(status --cookie "$work/new-reset-password.cookies" "$managed_viewer")" == 403 ]]
[[ "$(status --cookie "$work/directory.cookies" "$managed_viewer")" == 403 ]]
DEMO_PASSWORD="$reset_password" DEMO_AGENT='Mozilla/5.0 (Windows NT 10.0) Chrome/120.0' login viewer@example.test "$work/session-a.cookies"
DEMO_PASSWORD="$reset_password" DEMO_AGENT='Mozilla/5.0 (Android 14; Mobile) Firefox/120.0' login viewer@example.test "$work/session-b.cookies"

# References are synthetic registry identifiers, not authentication cookies.
session_ref() {
    php -r '$db=new PDO("sqlite:var/activity.sqlite"); $s=$db->prepare("SELECT session_ref FROM novora_uc_sessions WHERE source=? AND subject_key=? AND browser=? AND revoked_at IS NULL"); $s->execute(["novora-demo",hash("sha256",$argv[1]),$argv[2]]); $r=$s->fetchAll(PDO::FETCH_COLUMN); if(count($r)!==1) exit(1); echo $r[0];' "$1" "$2"
}
session_field() {
    php -r '$dom=new DOMDocument(); @$dom->loadHTML(file_get_contents($argv[1])); $xpath=new DOMXPath($dom); foreach($xpath->query("//form") as $form){if(!str_contains($form->getAttribute("action"),$argv[2])) continue; $values=[]; foreach($xpath->query(".//input",$form) as $input){$values[$input->getAttribute("name")]=$input->getAttribute("value");} if(($values["operation"]??null)===$argv[3] && ($values["reference"]??"")===$argv[4]){echo $values["_token"]??""; exit;}}exit(1);' "$1" "$2" "$3" "$4"
}
session_post() {
    local jar="$1" url="$2" operation="$3" reference="$4" csrf="$5"
    status --cookie "$jar" --cookie-jar "$jar" \
        --data-urlencode "operation=$operation" --data-urlencode "reference=$reference" --data-urlencode "_token=$csrf" "$url"
}
reference_a="$(session_ref 2 Chrome)"
reference_b="$(session_ref 2 Firefox)"
[[ "$reference_a" != "$reference_b" ]]
curl --silent --show-error --fail --cookie "$work/session-a.cookies" --cookie-jar "$work/session-a.cookies" "$own_sessions" > "$work/sessions-a.html"
grep -q 'Current session' "$work/sessions-a.html"
grep -q 'Chrome · Windows' "$work/sessions-a.html"
grep -q 'Firefox · Android' "$work/sessions-a.html"
grep -q 'Revoke all other sessions' "$work/sessions-a.html"
if grep -Fq "$reference_a" "$work/sessions-a.html"; then exit 1; fi
token_b="$(session_field "$work/sessions-a.html" '/account/sessions' one "$reference_b")"
[[ -n "$token_b" ]]
[[ "$(status --cookie "$work/session-a.cookies" "$own_sessions?id=1")" == 400 ]]
[[ "$(session_post "$work/session-a.cookies" "$own_sessions" one "$reference_b" invalid)" == 403 ]]
[[ "$(session_post "$work/session-a.cookies" "$own_sessions" one "$reference_a" "$token_b")" == 403 ]]
[[ "$(session_post "$work/session-a.cookies" "$own_sessions" one "$reference_b" "$token_b")" == 303 ]]
[[ "$(status --cookie "$work/session-a.cookies" "$base/account")" == 200 ]]
[[ "$(status --cookie "$work/session-b.cookies" --cookie-jar "$work/session-b.cookies" "$base/account")" == 303 ]]
[[ "$(status --cookie "$work/session-b.cookies" "$base/account")" == 302 ]]

# Administrative reads and writes are independently authorized and target-bound.
curl --silent --show-error --fail --cookie "$work/admin.cookies" --cookie-jar "$work/admin.cookies" "$managed_viewer" > "$work/sessions-admin.html"
grep -q 'Managed sessions' "$work/sessions-admin.html"
grep -q 'Revoke all sessions' "$work/sessions-admin.html"
unknown_viewer="$(session_ref 2 Unknown)"
admin_token="$(session_field "$work/sessions-admin.html" '/users/sessions' one "$unknown_viewer")"
[[ -n "$admin_token" ]]
[[ "$(session_post "$work/admin.cookies" "$base/admin/users/sessions?id=3" one "$unknown_viewer" "$admin_token")" == 403 ]]
[[ "$(session_post "$work/admin.cookies" "$managed_viewer" one "$unknown_viewer" "$admin_token")" == 303 ]]
[[ "$(status --cookie "$work/new-reset-password.cookies" --cookie-jar "$work/new-reset-password.cookies" "$base/account")" == 303 ]]
curl --silent --show-error --fail --cookie "$work/admin.cookies" "$base/admin/users/sessions?id=1" > "$work/protected-sessions.html"
if grep -q 'Revoke all sessions' "$work/protected-sessions.html"; then exit 1; fi
[[ "$(status --cookie "$work/admin.cookies" "$base/admin/users")" == 200 ]]

# Bulk revocation keeps the initiating session, even after the ended rows are purged.
DEMO_PASSWORD="$reset_password" DEMO_AGENT='Mozilla/5.0 (Android 14; Mobile) Firefox/120.0' login viewer@example.test "$work/session-b.cookies"
DEMO_PASSWORD="$reset_password" DEMO_AGENT='Mozilla/5.0 (iPad) Safari/604.1' login viewer@example.test "$work/session-c.cookies"
curl --silent --show-error --fail --cookie "$work/session-a.cookies" "$own_sessions" > "$work/sessions-bulk.html"
bulk_token="$(session_field "$work/sessions-bulk.html" '/account/sessions' others '')"
[[ -n "$bulk_token" ]]
[[ "$(session_post "$work/session-a.cookies" "$own_sessions" others '' "$bulk_token")" == 303 ]]
php bin/console novora:sessions:maintenance purge --no-interaction
[[ "$(status --cookie "$work/session-b.cookies" --cookie-jar "$work/session-b.cookies" "$base/account")" == 303 ]]
[[ "$(status --cookie "$work/session-c.cookies" --cookie-jar "$work/session-c.cookies" "$base/account")" == 303 ]]
[[ "$(status --cookie "$work/session-a.cookies" "$base/account")" == 200 ]]
php -r '$db=new PDO("sqlite:var/activity.sqlite"); $s=$db->prepare("SELECT COUNT(*) FROM novora_uc_sessions WHERE source=? AND subject_key=? AND revoked_at IS NULL"); $s->execute(["novora-demo",hash("sha256","2")]); if((int)$s->fetchColumn()!==1) exit(1);'

# A revoked session must be rejected before native firewall operations, too.
DEMO_AGENT='Mozilla/5.0 (Windows NT 10.0) Edg/120.0' login admin@example.test "$work/admin-extra.cookies"
admin_extra_ref="$(session_ref 1 Edge)"
curl --silent --show-error --fail --cookie "$work/admin.cookies" "$own_sessions" > "$work/admin-own-sessions.html"
admin_extra_token="$(session_field "$work/admin-own-sessions.html" '/account/sessions' one "$admin_extra_ref")"
[[ -n "$admin_extra_token" ]]
curl --silent --show-error --fail --cookie "$work/admin-extra.cookies" "$base/admin/users/detail?id=2" > "$work/admin-extra-profile.html"
[[ "$(session_post "$work/admin.cookies" "$own_sessions" one "$admin_extra_ref" "$admin_extra_token")" == 303 ]]
if grep -q '_novora_switch_user' "$work/admin-extra-profile.html"; then
    extra_switch_token="$(form_field "$work/admin-extra-profile.html" '/users/switch' '_csrf_token')"
    [[ "$(status --cookie "$work/admin-extra.cookies" --cookie-jar "$work/admin-extra.cookies" --data-urlencode '_novora_switch_user=viewer@example.test' --data-urlencode "_csrf_token=$extra_switch_token" "$base/admin/users/switch")" == 303 ]]
else
    [[ "$(status --cookie "$work/admin-extra.cookies" --cookie-jar "$work/admin-extra.cookies" "$base/admin/users")" == 303 ]]
fi
[[ "$(status --cookie "$work/admin-extra.cookies" "$base/admin/users")" == 302 ]]
[[ "$(status --cookie "$work/admin.cookies" "$base/admin/users")" == 200 ]]

# Simulate a registry outage only in the disposable SQLite fixture.
php -r '$db=new PDO("sqlite:var/activity.sqlite"); $db->exec("ALTER TABLE novora_uc_sessions RENAME TO unavailable_session_fixture");'
[[ "$(status --cookie "$work/session-a.cookies" "$base/account")" == 503 ]]
admin_success_count() {
    php -r '$db=new PDO("sqlite:var/activity.sqlite"); $s=$db->prepare("SELECT COUNT(*) FROM novora_uc_activity WHERE event_type=? AND subject_key=?"); $s->execute(["login_succeeded",hash("sha256","1")]); echo $s->fetchColumn();'
}
before_rejected_login="$(admin_success_count)"
login admin@example.test "$work/registry-outage.cookies" 503
[[ "$(admin_success_count)" == "$before_rejected_login" ]]
php -r '$db=new PDO("sqlite:var/activity.sqlite"); $db->exec("ALTER TABLE unavailable_session_fixture RENAME TO novora_uc_sessions");'
[[ "$(status --cookie "$work/registry-outage.cookies" "$base/admin/users")" == 302 ]]
echo "Rejected managed login did not record successful authentication."
[[ "$(status --cookie "$work/session-a.cookies" "$base/account")" == 200 ]]
# Expire the one remaining viewer sign-in without changing the application clock.
php -r '$db=new PDO("sqlite:var/activity.sqlite"); $s=$db->prepare("UPDATE novora_uc_sessions SET last_seen=0 WHERE source=? AND subject_key=? AND revoked_at IS NULL"); $s->execute(["novora-demo",hash("sha256","2")]); if($s->rowCount()!==1) exit(1);'
[[ "$(status --cookie "$work/session-a.cookies" --cookie-jar "$work/session-a.cookies" "$base/account")" == 303 ]]
[[ "$(status --cookie "$work/session-a.cookies" "$base/account")" == 302 ]]
php -r '$db=new PDO("sqlite:var/activity.sqlite"); $s=$db->prepare("SELECT event_type, COUNT(*) FROM novora_uc_activity WHERE subject_key=? AND event_type IN (?,?) GROUP BY event_type"); $s->execute([hash("sha256","2"),"session_revoked","session_others_revoked"]); $c=$s->fetchAll(PDO::FETCH_KEY_PAIR); if((int)($c["session_revoked"]??0)!==2 || (int)($c["session_others_revoked"]??0)!==1) exit(1);'
php bin/console novora:sessions:maintenance purge --no-interaction
echo "Managed session revocation, expiry, scope and outage checks passed."
echo "Checking authentication risk signals and privacy boundaries."
for attempt in $(seq 1 3); do
    DEMO_PASSWORD='wrong-synthetic-fixture-password' login viewer@example.test "$work/risk-failed-$attempt.cookies"
    [[ "$(status --cookie "$work/risk-failed-$attempt.cookies" "$base/account")" == 302 ]]
done
for attempt in $(seq 1 3); do
    DEMO_PASSWORD='wrong-synthetic-fixture-password' login "risk-unknown-$attempt@example.test" "$work/risk-unknown-$attempt.cookies"
    [[ "$(status --cookie "$work/risk-unknown-$attempt.cookies" "$base/account")" == 302 ]]
done
php -r '$db=new PDO("sqlite:var/activity.sqlite"); $codes=$db->query("SELECT DISTINCT detector FROM novora_uc_risk_alerts")->fetchAll(PDO::FETCH_COLUMN); foreach(["brute_force","failed_client","password_spraying","recovery_requests","recovery_target","unfamiliar_client"] as $code){if(!in_array($code,$codes,true)){fwrite(STDERR,"Missing risk signal: ".$code.PHP_EOL);exit(1);}} if(in_array("new_country",$codes,true)||in_array("impossible_travel",$codes,true))exit(1); $events=$db->query("SELECT * FROM novora_uc_risk_events")->fetchAll(PDO::FETCH_ASSOC); $alerts=$db->query("SELECT * FROM novora_uc_risk_alerts")->fetchAll(PDO::FETCH_ASSOC); $data=json_encode([$events,$alerts],JSON_THROW_ON_ERROR); foreach(["@example.test","127.0.0.1","wrong-synthetic-fixture-password","Mozilla/5.0"] as $raw){if(str_contains($data,$raw))exit(1);} foreach($events as $event){if($event["client_key"]!==null&&!preg_match("/\A[0-9a-f]{64}\z/",$event["client_key"]))exit(1); if($event["country"]!==null)exit(1);} foreach($alerts as $alert){if(in_array($alert["detector"],["password_spraying","failed_client","recovery_requests","recovery_target"],true)&&$alert["subject_key"]!==null)exit(1);}'
# Risk telemetry is intentionally fail-open, unlike the session registry.
php -r '$db=new PDO("sqlite:var/activity.sqlite"); $db->exec("ALTER TABLE novora_uc_risk_events RENAME TO unavailable_risk_fixture");'
DEMO_PASSWORD="$reset_password" login viewer@example.test "$work/risk-outage.cookies"
[[ "$(status --cookie "$work/risk-outage.cookies" "$base/account")" == 200 ]]
php -r '$db=new PDO("sqlite:var/activity.sqlite"); $db->exec("ALTER TABLE unavailable_risk_fixture RENAME TO novora_uc_risk_events");'
php bin/console novora:risk:maintenance purge --no-interaction
echo "Authentication risk signals, pseudonymous storage and fail-open monitoring checks passed."
echo "Checking Security Center authorization, filters and partial availability."
center="$base/admin/security"
[[ "$(status "$center")" == 302 ]]
[[ "$(status --cookie "$work/risk-outage.cookies" "$center")" == 403 ]]
[[ "$(status --cookie "$work/directory.cookies" "$center?id=2")" == 403 ]]
[[ "$(status --cookie "$work/admin.cookies" --data-urlencode 'operation=revoke' "$center")" == 405 ]]
[[ "$(status --cookie "$work/admin.cookies" "$center?id=999999")" == 404 ]]
[[ "$(status --cookie "$work/admin.cookies" "$center?period=365d")" == 400 ]]
[[ "$(status --cookie "$work/admin.cookies" "$center?severity=critical")" == 400 ]]
[[ "$(status --cookie "$work/admin.cookies" "$center?id%5B%5D=2")" == 400 ]]
curl --silent --show-error --fail --cookie "$work/admin.cookies" --dump-header "$work/center.headers" "$center" > "$work/center.html"
grep -qi '^Cache-Control:.*no-store' "$work/center.headers"
grep -qi '^Referrer-Policy: no-referrer' "$work/center.headers"
grep -qi '^X-Robots-Tag: noindex, nofollow' "$work/center.headers"
grep -q 'Security Center' "$work/center.html"
grep -q 'Recent presence' "$work/center.html"
grep -q 'Managed sessions' "$work/center.html"
grep -q 'Recent risk alerts' "$work/center.html"
grep -q 'Recent security activity' "$work/center.html"
grep -q 'Possible password spraying' "$work/center.html"
grep -q 'Retained alerts in period' "$work/center.html"
if grep -q 'Data unavailable' "$work/center.html"; then exit 1; fi
# Verify actual displayed counts against the disposable source, not a hardcoded dashboard mock.
php -r '$dom=new DOMDocument(); @$dom->loadHTML(file_get_contents($argv[1])); $xp=new DOMXPath($dom); $read=static function(string $heading)use($xp):int{$nodes=$xp->query("//section[@aria-labelledby=\"".$heading."\"]//strong[contains(@class,\"uc-sc-number\")]");if(!$nodes||$nodes->length!==1)exit(1);return (int)$nodes->item(0)->textContent;}; $accounts=new PDO("sqlite:var/demo.sqlite"); $db=new PDO("sqlite:var/activity.sqlite"); if($read("uc-sc-accounts")!==(int)$accounts->query("SELECT COUNT(*) FROM demo_accounts")->fetchColumn())exit(1); if($read("uc-sc-risk")!==(int)$db->query("SELECT COUNT(*) FROM novora_uc_risk_alerts WHERE source=\"novora-demo\"")->fetchColumn())exit(1); $html=file_get_contents($argv[1]); foreach($db->query("SELECT subject_key, scope_key, alert_id FROM novora_uc_risk_alerts")->fetchAll(PDO::FETCH_ASSOC) as $row){foreach($row as $value){if(is_string($value)&&str_contains($html,$value))exit(1);}} foreach($db->query("SELECT session_ref FROM novora_uc_sessions")->fetchAll(PDO::FETCH_COLUMN) as $ref){if(str_contains($html,$ref))exit(1);}' "$work/center.html"
curl --silent --show-error --fail --cookie "$work/admin.cookies" "$center?period=7d&severity=high" > "$work/center-high.html"
grep -q 'Possible password spraying' "$work/center-high.html"
grep -q 'High · 75/100' "$work/center-high.html"
if grep -q 'Repeated failed sign-ins for one target' "$work/center-high.html"; then exit 1; fi
curl --silent --show-error --fail --cookie "$work/admin.cookies" "$center?id=2&period=30d" > "$work/center-account.html"
grep -q 'Account security' "$work/center-account.html"
grep -q 'viewer@example.test' "$work/center-account.html"
grep -q 'Repeated failed sign-ins for one target' "$work/center-account.html"
grep -q '/admin/users/sessions?id=2' "$work/center-account.html"
if grep -q 'Possible password spraying' "$work/center-account.html"; then exit 1; fi
curl --silent --show-error --fail --cookie "$work/admin.cookies" "$base/admin/users/detail?id=2" > "$work/center-profile.html"
grep -q '/admin/security?id=2' "$work/center-profile.html"
curl --silent --show-error --fail --cookie "$work/directory.cookies" "$base/admin/users" > "$work/center-directory.html"
if grep -q '/admin/security' "$work/center-directory.html"; then exit 1; fi

# In the disposable fixture, grant only the source-wide dashboard role, not the
# section roles. Reauthenticate so the host refresh policy sees the new roles.
php -r '$db=new PDO("sqlite:var/demo.sqlite"); $s=$db->prepare("UPDATE demo_accounts SET roles=? WHERE id=3"); $s->execute([json_encode(["ROLE_USER_CENTER_ADMIN","ROLE_USER_CENTER_SECURITY"],JSON_THROW_ON_ERROR)]); if($s->rowCount()!==1)exit(1);'
login directory@example.test "$work/center-limited.cookies"
curl --silent --show-error --fail --cookie "$work/center-limited.cookies" "$center" > "$work/center-limited.html"
grep -q 'Security Center' "$work/center-limited.html"
grep -q 'In directory scope' "$work/center-limited.html"
grep -q 'No additional security telemetry' "$work/center-limited.html"
for hidden in 'uc-sc-alerts' 'uc-sc-activity' 'uc-sc-sessions' 'uc-sc-presence' 'uc-sc-severity'; do
    if grep -q "$hidden" "$work/center-limited.html"; then exit 1; fi
done

php -r '$db=new PDO("sqlite:var/activity.sqlite"); $db->exec("ALTER TABLE novora_uc_risk_alerts RENAME TO unavailable_risk_alerts_fixture");'
curl --silent --show-error --fail --cookie "$work/admin.cookies" "$center" > "$work/center-unavailable.html"
grep -q 'Data unavailable' "$work/center-unavailable.html"
grep -q 'In directory scope' "$work/center-unavailable.html"
grep -q 'Recent security activity' "$work/center-unavailable.html"
php -r '$db=new PDO("sqlite:var/activity.sqlite"); $db->exec("ALTER TABLE unavailable_risk_alerts_fixture RENAME TO novora_uc_risk_alerts");'
echo "Security Center authorization, filters, source counts, privacy and outage checks passed."
unset previous_viewer_password reset_password first_token second_token tampered_token token_prefix
if php bin/console novora:activity:maintenance purge --batch-size=0 --no-interaction; then
    echo "Expected an invalid batch size to fail." >&2
    exit 1
fi
php bin/console novora:activity:maintenance purge --batch-size=2 --time-limit=0 --no-interaction
php bin/console novora:recovery:outbox purge --batch-size=2 --time-limit=30 --no-interaction
echo "HTTP smoke passed: directory, account actions, activity history, presence, logout, avatar management, password change, lifecycle management, complete recovery, managed sessions, authentication risk monitoring and Security Center."
