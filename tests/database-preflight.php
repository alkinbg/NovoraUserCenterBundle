<?php

declare(strict_types=1);

use Novora\UserCenterBundle\Tests\Fixtures\DatabaseFixture;

require __DIR__.'/../vendor/autoload.php';

$fixture = new DatabaseFixture([]);

try {
    $connection = $fixture->connection;
    if ('sqlite' === $fixture->engine) {
        throw new LogicException('A server database is required for this workflow.');
    }
    $version = (string) $connection->fetchOne('SELECT VERSION()');
    $platform = $connection->getDatabasePlatform()::class;
    if (('postgres' === $fixture->engine && !str_contains($version, 'PostgreSQL'))
        || ('mariadb' === $fixture->engine && !str_contains($version, 'MariaDB'))
        || ('mysql' === $fixture->engine && (str_contains($version, 'MariaDB') || !str_starts_with($version, '8.4.')))) {
        throw new LogicException('Unexpected database engine or version.');
    }
    if ('postgres' !== $fixture->engine) {
        // Only the fixed, verified-empty disposable fixture database.
        $connection->executeStatement('ALTER DATABASE novora_compatibility_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    }
    if ('алкин' !== $connection->fetchOne("SELECT LOWER('АЛКИН')")) {
        throw new LogicException('The fixture database must support Cyrillic case conversion.');
    }

    printf("Database: %s\nPlatform: %s\nDBAL: %s\n", $version, $platform, \Composer\InstalledVersions::getPrettyVersion('doctrine/dbal'));
} finally {
    $fixture->close();
}
