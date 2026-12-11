<?php

declare(strict_types=1);

use Composer\InstalledVersions;

require getcwd().'/vendor/autoload.php';

$package = 'alkinbg/novora-user-center-bundle';
$expected = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR)['package'];
$lock = json_decode(file_get_contents('composer.lock'), true, 512, JSON_THROW_ON_ERROR);
$installed = null;
foreach ($lock['packages'] as $entry) {
    if ($entry['name'] === $package) {
        $installed = $entry;
        break;
    }
}
if (null === $installed || $expected['version'] !== $installed['version']
    || $expected['dist'] !== $installed['dist'] || isset($installed['source'])) {
    throw new RuntimeException('Expected the exact ZIP distribution, not a path/source checkout.');
}
$path = InstalledVersions::getInstallPath($package);
if (null === $path || !is_dir($path) || is_link($path)) {
    throw new RuntimeException('Expected a real installed distribution directory.');
}
foreach (['tests', 'examples', '.github', '.git'] as $developmentPath) {
    if (file_exists($path.'/'.$developmentPath)) {
        throw new RuntimeException('Unexpected development files in the distribution.');
    }
}
if (InstalledVersions::isInstalled('phpunit/phpunit')) {
    throw new RuntimeException('The consumer must not install bundle development dependencies.');
}
echo "NOVORA_DIST composer_install=archive development_dependencies=absent\n";
