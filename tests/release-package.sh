#!/usr/bin/env bash
set -euo pipefail

repo="$(cd "$(dirname "$0")/.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT
cd "$repo"
# GitHub source distributions apply the same export-ignore attributes. Use
# only committed content, not a dirty working tree or a path symlink.
git archive --format=zip --prefix=novora-user-center-bundle/ HEAD > "$work/novora.zip"
python3 tests/release-package.py "$work/novora.zip" "$work/repository.json"
export NOVORA_TEST_DIST_METADATA="$work/repository.json"

# Exercise the read-only installation with no optional or development packages.
bash examples/minimal-host/tests/install.sh

# The separate complete demo exercises optional modules with the SAME ZIP.
mkdir "$work/demo"
cp -R examples/demo/. "$work/demo/"
cd "$work/demo"
if [[ -e vendor || -e var || -e composer.lock ]]; then
    echo "The source demo must be clean." >&2
    exit 1
fi
php -r '
    $j=json_decode(file_get_contents("composer.json"),true,512,JSON_THROW_ON_ERROR);
    $j["repositories"]=[json_decode(file_get_contents(getenv("NOVORA_TEST_DIST_METADATA")),true,512,JSON_THROW_ON_ERROR)];
    $j["require"]["alkinbg/novora-user-center-bundle"]="1.0.0-RC1";
    file_put_contents("composer.json",json_encode($j,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL);
'
constraints=()
if [[ -n "${SYMFONY_VERSION:-}" ]]; then
    mapfile -t packages < <(php -r '$j=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR); $d=json_decode(file_get_contents("composer.json"),true,512,JSON_THROW_ON_ERROR); foreach(array_unique(array_merge(array_keys($j["require"]),array_keys($d["require"]))) as $p) if(str_starts_with($p,"symfony/"))echo $p,PHP_EOL;' "$repo/composer.json")
    for package in "${packages[@]}"; do
        constraints+=(--with "${package}:${SYMFONY_VERSION}")
    done
fi
composer update --no-dev --no-interaction --prefer-dist "${constraints[@]}"
php "$repo/tests/Fixtures/verify-dist.php" "$NOVORA_TEST_DIST_METADATA"
composer audit --no-interaction
bash tests/http-smoke.sh
echo "NOVORA_DIST read_only_host=pass full_demo=pass"
