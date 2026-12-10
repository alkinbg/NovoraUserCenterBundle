<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Recovery\RecoveryRequest;
use Novora\UserCenterBundle\Recovery\RecoverySettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RecoverySettingsTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function unsafeOrigins(): iterable
    {
        yield 'HTTP' => ['http://example.test'];
        yield 'relative' => ['//example.test'];
        yield 'credentials' => ['https://user:password@example.test'];
        yield 'path' => ['https://example.test/reset'];
        yield 'query' => ['https://example.test?host=evil.test'];
        yield 'fragment' => ['https://example.test#fragment'];
        yield 'backslash' => ['https://example.test\\evil.test'];
        yield 'trailing slash' => ['https://example.test/'];
    }

    #[DataProvider('unsafeOrigins')]
    public function testUnsafeOriginsAreRejected(string $origin): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RecoverySettings($origin, 'security@example.test', 'app_login');
    }

    /** @return iterable<string, array{string}> */
    public static function unsafePaths(): iterable
    {
        yield 'absolute' => ['https://evil.test/login'];
        yield 'protocol relative' => ['//evil.test/login'];
        yield 'backslash' => ['/\\evil.test/login'];
        yield 'control character' => ["/login\n"];
    }

    #[DataProvider('unsafePaths')]
    public function testUnsafeRedirectsAreRejected(string $path): void
    {
        $settings = new RecoverySettings('https://example.test', 'security@example.test', 'app_login');
        $this->expectException(\LogicException::class);

        $settings->localPath($path);
    }

    public function testValidOriginAndPath(): void
    {
        $settings = new RecoverySettings('https://example.test:8443', 'security@example.test', 'app_login', 'bg');
        self::assertSame('https://example.test:8443/reset-password/verify?token=fixture', $settings->publicOrigin.$settings->localPath('/reset-password/verify?token=fixture'));
        self::assertSame('bg', $settings->locale);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidIdentifiers(): iterable
    {
        yield 'empty' => [''];
        yield 'blank' => ['  '];
        yield 'too long' => [str_repeat('x', 257)];
        yield 'control' => ["a\0b"];
    }

    #[DataProvider('invalidIdentifiers')]
    public function testInvalidIdentifiersAreRejected(string $identifier): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RecoveryRequest($identifier);
    }
}
