#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."
if [[ -e var/demo.sqlite || -e var/activity.sqlite || -e var/mailbox ]]; then
    echo "Refusing to overwrite an existing demo database." >&2
    exit 1
fi
export APP_SECRET="$(php -r 'echo bin2hex(random_bytes(32));')"
export NOVORA_RECOVERY_OUTBOX_KEY="$(php -r 'echo base64_encode(random_bytes(32));')"
export DEMO_PASSWORD="$(php -r 'echo bin2hex(random_bytes(16));')"

php bin/console demo:seed --no-interaction
php bin/console messenger:setup-transports --no-interaction
php bin/console novora:recovery:outbox install --no-interaction
php bin/console novora:activity:maintenance install --no-interaction
php bin/console novora:sessions:maintenance install --no-interaction
php bin/console novora:risk:maintenance install --no-interaction
php bin/console assets:install public --no-interaction
# Give one synthetic disabled account a credential so its enable screen is available.
php -r '$db=new PDO("sqlite:var/demo.sqlite"); $s=$db->prepare("UPDATE demo_accounts SET passwordHash=? WHERE id=5 AND enabled=0"); $s->execute([password_hash(getenv("DEMO_PASSWORD"),PASSWORD_BCRYPT)]); if($s->rowCount()!==1)exit(1);'

php -r '$image=imagecreatetruecolor(64,64); imagefill($image,0,0,imagecolorallocate($image,25,110,110)); imagefilledellipse($image,32,32,34,34,imagecolorallocate($image,200,244,234)); if(!imagepng($image,"var/fixture-avatar.png"))exit(1);'

work="$(mktemp -d)"
php -S 127.0.0.1:8089 -t public > "$work/server.log" 2>&1 &
server=$!
cleanup() {
    kill "$server" 2>/dev/null || true
    wait "$server" 2>/dev/null || true
    rm -rf -- "$work"
}
trap cleanup EXIT
for attempt in $(seq 1 30); do
    if curl --silent --fail http://127.0.0.1:8089/login >/dev/null; then break; fi
    sleep 1
done
curl --silent --fail http://127.0.0.1:8089/login >/dev/null
node tests/browser/audit.mjs
