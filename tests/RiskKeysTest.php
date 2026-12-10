<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Risk\RiskConfiguration;
use Novora\UserCenterBundle\Risk\RiskEventType;
use Novora\UserCenterBundle\Risk\RiskFinding;
use Novora\UserCenterBundle\Risk\RiskKeys;
use Novora\UserCenterBundle\Risk\RiskLocation;
use Novora\UserCenterBundle\Risk\RiskObservation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RiskKeysTest extends TestCase
{
    public function testCorrelationKeysAreSecretSourceAndDomainScoped(): void
    {
        $secret = str_repeat('fixture-', 8);
        $configuration = new RiskConfiguration('fixture-a', ['main']);
        $a = new RiskKeys($configuration, $secret);
        $b = new RiskKeys(new RiskConfiguration('fixture-b', ['main']), $secret);
        $c = new RiskKeys($configuration, str_repeat('other-', 8));
        $key = $a->client('192.0.2.1');
        self::assertNotNull($key);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $key);
        self::assertNotSame(hash('sha256', '192.0.2.1'), $key);
        self::assertSame($key, $a->client('::ffff:192.0.2.1'));
        self::assertSame($a->client('2001:db8::1'), $a->client('2001:0db8:0:0:0:0:0:1'));
        self::assertNotSame($key, $b->client('192.0.2.1'));
        self::assertNotSame($key, $c->client('192.0.2.1'));
        self::assertNotSame($key, $a->target(null, '192.0.2.1'));
        self::assertNotSame($key, $a->profile('192.0.2.1'));
        self::assertSame($a->target(null, 'alice@example.test'), $a->target(null, ' ALICE@example.test '));
        self::assertNotSame($a->target('A', null), $a->target('a', null));
        self::assertSame($a->target('A', null), $a->target('A', 'alias@example.test'));
    }

    /** @return iterable<string, array{?string}> */
    public static function invalidIdentifiers(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [''];
        yield 'too long' => [str_repeat('x', 257)];
        yield 'control' => ["fixture\0value"];
        yield 'invalid UTF-8' => ["\xff"];
    }

    #[DataProvider('invalidIdentifiers')]
    public function testInvalidIdentifiersAreNotCorrelated(?string $identifier): void
    {
        $keys = new RiskKeys(new RiskConfiguration('fixture', ['main']), str_repeat('x', 32));
        self::assertNull($keys->target(null, $identifier));
        self::assertNull($keys->client('invalid-ip'));
    }

    public function testAssociativeFirewallConfigurationIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RiskConfiguration('fixture', ['named' => 'main']);
    }

    public function testShortSecretIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RiskKeys(new RiskConfiguration('fixture', ['main']), 'short');
    }

    public function testObservationRejectsRawIdentifiers(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RiskObservation(RiskEventType::LoginFailed, 1000, targetKey: 'fixture@example.test');
    }

    public function testFindingRejectsUnboundedCustomCode(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RiskFinding('<unsafe>', 50, str_repeat('a', 64), null, 300);
    }

    public function testGeolocationReducesCoordinatePrecisionAndIncludesUncertainty(): void
    {
        $location = new RiskLocation('BG', 42.6977, 23.3219, 25);
        self::assertSame(42.7, $location->latitude);
        self::assertSame(23.3, $location->longitude);
        self::assertSame(35.0, $location->accuracyKm);
        self::assertSame(0.0, $location->minimumDistance($location));
        self::assertNull($location->minimumDistance(new RiskLocation('BG')));
    }
}
