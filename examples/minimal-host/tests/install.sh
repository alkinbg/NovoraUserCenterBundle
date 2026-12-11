#!/usr/bin/env bash
set -euo pipefail

# Run in a temporary copy. Neither the source fixture nor an existing project is modified.
repo="$(cd "$(dirname "$0")/../../.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT
cp -R "$repo/examples/minimal-host/." "$work/"
cd "$work"
if [[ -e vendor || -e var || -e composer.lock || -e config/packages/novora_user_center.yaml ]]; then
    echo "The source fixture must be clean." >&2
    exit 1
fi
export APP_SECRET="$(php -r 'echo bin2hex(random_bytes(32));')"
export HOST_FIXTURE_PASSWORD="$(php -r 'echo bin2hex(random_bytes(16));')"

if [[ -n "${SYMFONY_VERSION:-}" ]]; then
    # Keep the existing host's Symfony kernel and direct dependencies on the
    # selected branch even during the subsequent package installation.
    composer require --no-update --no-interaction \
        "symfony/asset:$SYMFONY_VERSION" \
        "symfony/framework-bundle:$SYMFONY_VERSION" \
        "symfony/security-bundle:$SYMFONY_VERSION" \
        "symfony/translation:$SYMFONY_VERSION" \
        "symfony/twig-bundle:$SYMFONY_VERSION" \
        "symfony/yaml:$SYMFONY_VERSION"
fi
composer install --no-interaction --prefer-dist
php tests/seed.php
php tests/verify.php before
schema="$(php -r '$db=new PDO("sqlite:var/host.sqlite"); echo hash("sha256",json_encode($db->query("SELECT * FROM sqlite_master ORDER BY name")->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR));')"
data="$(php -r '$db=new PDO("sqlite:var/host.sqlite"); echo hash("sha256",json_encode($db->query("SELECT * FROM employees ORDER BY employeeId")->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR));')"

# Normally exercise the documented local checkout. Release rehearsal instead
# installs the exported ZIP via a fixture-only Composer package repository.
if [[ -n "${NOVORA_TEST_DIST_METADATA:-}" ]]; then
    php -r '$j=json_decode(file_get_contents("composer.json"),true,512,JSON_THROW_ON_ERROR); $j["repositories"]["novora-dist"]=json_decode(file_get_contents(getenv("NOVORA_TEST_DIST_METADATA")),true,512,JSON_THROW_ON_ERROR); file_put_contents("composer.json",json_encode($j,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL);'
    composer require 'alkinbg/novora-user-center-bundle:1.0.0-RC1' --no-interaction --prefer-dist --update-no-dev
    php "$repo/tests/Fixtures/verify-dist.php" "$NOVORA_TEST_DIST_METADATA"
else
    composer config repositories.novora-user-center path "$repo"
    composer require 'alkinbg/novora-user-center-bundle:@dev' --no-interaction --prefer-dist
fi
php -r '$path="config/bundles.php"; $bundles=require $path; $bundles["Novora\\UserCenterBundle\\NovoraUserCenterBundle"]=["all"=>true]; file_put_contents($path,"<?php\n\nreturn ".var_export($bundles,true).";\n");'
cp "$repo/examples/employee.yaml" config/packages/novora_user_center.yaml
mkdir -p config/routes public
cp "$repo/examples/routes.yaml" config/routes/novora_user_center.yaml

php bin/console cache:clear --no-interaction
php bin/console assets:install public --no-interaction
php bin/console lint:container
php bin/console debug:router novora_user_center_index
php bin/console router:match /admin/user-center/users --method=GET
php bin/console config:dump-reference novora_user_center > "$work/config-reference.yaml"
php tests/verify.php after
composer audit --no-interaction

[[ "$schema" == "$(php -r '$db=new PDO("sqlite:var/host.sqlite"); echo hash("sha256",json_encode($db->query("SELECT * FROM sqlite_master ORDER BY name")->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR));')" ]]
[[ "$data" == "$(php -r '$db=new PDO("sqlite:var/host.sqlite"); echo hash("sha256",json_encode($db->query("SELECT * FROM employees ORDER BY employeeId")->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR));')" ]]
echo "NOVORA_HOST existing_schema=unchanged existing_rows=unchanged"
