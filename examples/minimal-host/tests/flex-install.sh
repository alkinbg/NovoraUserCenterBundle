#!/usr/bin/env bash
set -euo pipefail

# Actual Composer/Flex operations in an isolated host, never in the checkout.
repo="$(cd "$(dirname "$0")/../../.." && pwd)"
work="$(mktemp -d)"
server=''
cleanup() {
    if [[ -n "$server" ]]; then
        kill "$server" 2>/dev/null || true
        wait "$server" 2>/dev/null || true
    fi
    rm -rf -- "$work"
}
trap cleanup EXIT
mkdir "$work/host"
cp -R "$repo/examples/minimal-host/." "$work/host/"
cd "$work/host"
if [[ -e vendor || -e var || -e composer.lock || -e symfony.lock || -e config/packages/novora_user_center.yaml || -e config/routes/novora_user_center.yaml ]]; then
    echo "The source fixture must be clean." >&2
    exit 1
fi

export APP_SECRET="$(php -r 'echo bin2hex(random_bytes(32));')"
export HOST_FIXTURE_PASSWORD="$(php -r 'echo bin2hex(random_bytes(16));')"
export APP_ENV=test
export COMPOSER_HOME="$work/composer-home"
export COMPOSER_CACHE_DIR="$work/composer-cache"
export SYMFONY_ALLOW_CONTRIB=1
unset SYMFONY_ENDPOINT

# Serve precisely the committed compiled recipe on a loopback-only server.
port="$(python3 -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1]); s.close()')"
python3 -m http.server "$port" --bind 127.0.0.1 --directory "$repo/recipes/flex" >"$work/recipe-server.log" 2>&1 &
server=$!
endpoint="http://127.0.0.1:$port/index.json"
for attempt in $(seq 1 30); do
    if curl --silent --fail "$endpoint" >/dev/null; then break; fi
    sleep 1
done
curl --silent --fail "$endpoint" >/dev/null

# No other recipe endpoint; HTTP and contrib consent are fixture-local only.
# Keep the requested kernel branch and simulate the future 1.0 package version
# through Composer's path-repository metadata, without publishing/tagging it.
export NOVORA_FIXTURE_ENDPOINT="$endpoint" NOVORA_FIXTURE_REPOSITORY="$repo"
php -r '
    $path="composer.json";
    $j=json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
    $j["require"]["symfony/flex"]="^2.4";
    if (($version=getenv("SYMFONY_VERSION"))!==false && $version!=="") {
        foreach ($j["require"] as $name=>$constraint) {
            if (str_starts_with($name,"symfony/") && $name!=="symfony/flex") $j["require"][$name]=$version;
        }
    }
    $j["config"]["allow-plugins"]=["symfony/flex"=>true];
    $j["config"]["secure-http"]=false;
    $j["repositories"]["novora-user-center"]=["type"=>"path","url"=>getenv("NOVORA_FIXTURE_REPOSITORY"),"options"=>["symlink"=>false,"versions"=>["alkinbg/novora-user-center-bundle"=>"1.0.x-dev"]]];
    $j["extra"]["symfony"]=["endpoint"=>[getenv("NOVORA_FIXTURE_ENDPOINT")],"allow-contrib"=>true];
    $j["scripts"]=["auto-scripts"=>["cache:clear"=>"symfony-cmd","assets:install %PUBLIC_DIR%"=>"symfony-cmd"],"post-install-cmd"=>["@auto-scripts"],"post-update-cmd"=>["@auto-scripts"]];
    file_put_contents($path,json_encode($j,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL);
'
mkdir -p public config/routes
# Composer auto-scripts expect an executable host console. This is a disposable copy.
chmod +x bin/console
composer install --no-interaction --prefer-dist
php tests/seed.php
php tests/verify.php before

snapshot() {
    php -r '$db=new PDO("sqlite:var/host.sqlite"); echo hash("sha256",json_encode([$db->query("SELECT * FROM sqlite_master ORDER BY name")->fetchAll(PDO::FETCH_ASSOC),$db->query("SELECT * FROM employees ORDER BY employeeId")->fetchAll(PDO::FETCH_ASSOC)],JSON_THROW_ON_ERROR));'
}
baseline="$(snapshot)"
# Compare every versioned host-owned source/config file, not Symfony's
# regenerated config/reference.php or config/schema.json. Flex may reformat
# bundles.php, so compare its registered array separately.
(
    cd "$repo/examples/minimal-host"
    find src config -type f ! -path 'config/bundles.php' -print0
) | sort -z | xargs -0 sha256sum > "$work/host-files.sha256"
php -r 'echo json_encode(require "config/bundles.php",JSON_THROW_ON_ERROR);' > "$work/host-bundles.json"
printf 'unrelated host file\n' > public/host.txt
host_asset="$(sha256sum public/host.txt)"
php -r 'echo PHP_VERSION,PHP_EOL;'
composer require 'alkinbg/novora-user-center-bundle:1.0.x-dev' --no-interaction --prefer-dist
composer recipes alkinbg/novora-user-center-bundle
php -r '
    $r=json_decode(file_get_contents("symfony.lock"),true,512,JSON_THROW_ON_ERROR)["alkinbg/novora-user-center-bundle"]??[];
    $expected=json_decode(file_get_contents(getenv("NOVORA_FIXTURE_REPOSITORY")."/recipes/flex/alkinbg.novora-user-center-bundle.1.0.json"),true,512,JSON_THROW_ON_ERROR)["manifests"]["alkinbg/novora-user-center-bundle"]["ref"];
    if (($r["recipe"]["version"]??null)!=="1.0" || ($r["recipe"]["ref"]??null)!==$expected) throw new RuntimeException("Actual Flex recipe not installed.");
    $files=$r["files"]??[]; sort($files);
    if ($files!==["config/packages/novora_user_center.yaml","config/routes/novora_user_center.yaml"]) throw new RuntimeException("Unexpected recipe-owned files.");
    $bundles=require "config/bundles.php";
    if (($bundles["Novora\\UserCenterBundle\\NovoraUserCenterBundle"]??null)!==["all"=>true]) throw new RuntimeException("Flex did not register the bundle.");
'
cmp config/packages/novora_user_center.yaml "$repo/recipes/alkinbg/novora-user-center-bundle/1.0/config/packages/novora_user_center.yaml"
cmp config/routes/novora_user_center.yaml "$repo/recipes/alkinbg/novora-user-center-bundle/1.0/config/routes/novora_user_center.yaml"
php bin/console lint:container
php tests/verify-flex.php inactive
[[ "$(snapshot)" == "$baseline" ]]
sha256sum --check "$work/host-files.sha256"

# Explicitly activate the documented, read-only Employee directory. Both files
# are the recipe-owned files, so real Flex uninstall will remove them.
cp "$repo/examples/employee.yaml" config/packages/novora_user_center.yaml
sed -i '/^novora_user_center:$/a\    enabled: true' config/packages/novora_user_center.yaml
cp "$repo/examples/routes.yaml" config/routes/novora_user_center.yaml
php bin/console cache:clear --no-interaction
php bin/console assets:install public --no-interaction
php bin/console lint:container
php tests/verify.php after
php tests/verify-flex.php active
[[ "$(snapshot)" == "$baseline" ]]
sha256sum --check "$work/host-files.sha256"

# Rehearse standard Flex removal, including edited recipe-owned files.
composer remove alkinbg/novora-user-center-bundle --no-interaction
php bin/console lint:container
php tests/verify.php before
php tests/verify-flex.php removed
[[ ! -e config/packages/novora_user_center.yaml && ! -e config/routes/novora_user_center.yaml ]]
[[ ! -e public/bundles/novorausercenter ]]
php -r '$j=json_decode(file_get_contents("symfony.lock"),true,512,JSON_THROW_ON_ERROR); if(isset($j["alkinbg/novora-user-center-bundle"]))exit(1); echo json_encode(require "config/bundles.php",JSON_THROW_ON_ERROR);' > "$work/restored-bundles.json"
cmp "$work/host-bundles.json" "$work/restored-bundles.json"
[[ "$(snapshot)" == "$baseline" && "$(sha256sum public/host.txt)" == "$host_asset" ]]
sha256sum --check "$work/host-files.sha256"
composer audit --no-interaction
echo "NOVORA_FLEX install=pass activate=pass uninstall=pass schema=unchanged rows=unchanged host_files=unchanged"
