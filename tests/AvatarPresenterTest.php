<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Avatar\AvatarPresenter;
use Novora\UserCenterBundle\Avatar\AvatarProviderInterface;
use Novora\UserCenterBundle\Avatar\GravatarProvider;
use Novora\UserCenterBundle\Directory\UserRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class AvatarPresenterTest extends TestCase
{
    public function testInitialsDoNotRequireAnExternalService(): void
    {
        $presenter = new AvatarPresenter('name', $this->createStub(UrlGeneratorInterface::class));
        $avatar = $presenter->present(new UserRecord('2', ['name' => '  Мария   Иванова  ']));
        self::assertSame('МИ', $avatar->initials);
        self::assertNull($avatar->url);
        self::assertSame('?', $presenter->present(new UserRecord('3', ['name' => null]))->initials);
        self::assertSame('A', $presenter->present(new UserRecord('4', ['name' => 'Alex']))->initials);
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeUrls(): iterable
    {
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'insecure' => ['http://example.test/avatar.png'];
        yield 'protocol relative' => ['//example.test/avatar.png'];
        yield 'credentials' => ['https://user:secret@example.test/avatar.png'];
        yield 'backslash' => ["/\\example.test/avatar.png"];
        yield 'control character' => ["https://example.test/\nimage.png"];
        yield 'data URI' => ['data:image/svg+xml,test'];
    }

    #[DataProvider('unsafeUrls')]
    public function testUnsafeProviderUrlsFallBackToInitials(string $url): void
    {
        $provider = $this->createStub(AvatarProviderInterface::class);
        $provider->method('url')->willReturn($url);
        $presenter = new AvatarPresenter('name', $this->createStub(UrlGeneratorInterface::class), provider: $provider);

        self::assertNull($presenter->present(new UserRecord('1', ['name' => 'Sample Person']))->url);
    }

    public function testGravatarUsesExplicitNormalizedEmailHash(): void
    {
        $record = new UserRecord('2', ['name' => 'Sample Person', 'mail' => ' TEST@example.test ']);
        $provider = new GravatarProvider('mail');
        $url = 'https://gravatar.com/avatar/'.hash('sha256', 'test@example.test').'?s=256&d=blank&r=g';
        self::assertSame($url, $provider->url($record));
        self::assertNull($provider->url(new UserRecord('3', ['mail' => 'invalid'])));
        $custom = $this->createStub(AvatarProviderInterface::class);
        $custom->method('url')->willReturn('/private/avatar/2');
        $presenter = new AvatarPresenter('name', $this->createStub(UrlGeneratorInterface::class), provider: $custom, gravatar: $provider);
        self::assertSame('/private/avatar/2', $presenter->page([$record])[2]->url);
        self::assertSame($url, (new AvatarPresenter('name', $this->createStub(UrlGeneratorInterface::class), gravatar: $provider))->present($record)->url);
    }
}
