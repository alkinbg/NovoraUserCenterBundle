<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Activity\ActivityConfiguration;
use Novora\UserCenterBundle\Activity\ActivityIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ActivityConfigurationTest extends TestCase
{
    /** @return iterable<string, array{string, array<array-key, string>, int, int, int, int}> */
    public static function invalidSettings(): iterable
    {
        yield 'invalid namespace' => ['UPPERCASE', ['main'], 300, 60, 30, 25];
        yield 'missing firewall' => ['test', [], 300, 60, 30, 25];
        yield 'duplicate firewall' => ['test', ['main', 'main'], 300, 60, 30, 25];
        yield 'non-list firewalls' => ['test', ['key' => 'main'], 300, 60, 30, 25];
        yield 'invalid firewall' => ['test', ['bad name'], 300, 60, 30, 25];
        yield 'overlapping intervals' => ['test', ['main'], 60, 60, 30, 25];
        yield 'unbounded retention' => ['test', ['main'], 300, 60, 366, 25];
        yield 'unbounded history' => ['test', ['main'], 300, 60, 30, 101];
    }

    /** @param array<array-key, string> $firewalls */
    #[DataProvider('invalidSettings')]
    public function testInvalidConfigurationIsRejected(string $source, array $firewalls, int $window, int $interval, int $retention, int $limit): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ActivityConfiguration($source, $firewalls, $window, $interval, $retention, $limit);
    }

    public function testIdentityCannotContainNullBytes(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        ActivityIdentity::key("bad\0id");
    }
}
