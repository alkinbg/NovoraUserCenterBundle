<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Activity\ActivityType;
use Novora\UserCenterBundle\Lifecycle\LifecycleOperation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Loader\XliffFileLoader;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class TranslationCatalogTest extends TestCase
{
    private const string DOMAIN = 'NovoraUserCenter';

    /** @return iterable<string, array{string, string}> */
    public static function locales(): iterable
    {
        yield 'English' => ['en', 'en'];
        yield 'Bulgarian' => ['bg', 'bg'];
        yield 'regional English' => ['en_GB', 'en'];
        yield 'regional Bulgarian' => ['bg_BG', 'bg'];
        yield 'German host with English fallback' => ['de', 'en'];
        yield 'Japanese host with English fallback' => ['ja', 'en'];
    }

    #[DataProvider('locales')]
    public function testEveryBundleMessageResolvesInTheHostLocale(string $locale, string $expectedLocale): void
    {
        $translator = self::translator($locale);
        $expected = (new XliffFileLoader())->load(__DIR__.'/../translations/NovoraUserCenter.'.$expectedLocale.'.xlf', $expectedLocale, self::DOMAIN)->all(self::DOMAIN);
        self::assertNotEmpty($expected);
        foreach ($expected as $key => $message) {
            self::assertNotSame($key, $message);
            self::assertSame($message, $translator->trans($key, domain: self::DOMAIN), $key);
        }
        self::assertSame($locale, $translator->getLocale());

        foreach (ActivityType::cases() as $type) {
            self::assertArrayHasKey('activity.'.$type->value, $expected);
        }
        foreach (LifecycleOperation::cases() as $operation) {
            self::assertArrayHasKey('lifecycle.'.$operation->value, $expected);
            self::assertArrayHasKey('lifecycle.description.'.$operation->value, $expected);
        }
        foreach (['desktop', 'mobile', 'tablet', 'unknown'] as $device) {
            self::assertArrayHasKey('sessions.device.'.$device, $expected);
        }
        foreach (['low', 'medium', 'high'] as $severity) {
            self::assertArrayHasKey('security_center.severity.'.$severity, $expected);
        }
        foreach (['24h', '7d', '30d'] as $period) {
            self::assertArrayHasKey('security_center.period.'.$period, $expected);
        }
        foreach (['brute_force', 'failed_client', 'password_spraying', 'recovery_requests', 'recovery_target', 'unfamiliar_client', 'new_country', 'impossible_travel'] as $detector) {
            self::assertArrayHasKey('risk.'.$detector, $expected);
        }
        self::assertStringContainsString('42', $translator->trans('directory.view_account', ['%id%' => '42'], self::DOMAIN));
    }

    public function testHostCanOverrideBundleMessagesWithoutChangingOtherDomains(): void
    {
        $translator = self::translator('de');
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', ['directory.title' => 'Benutzerverwaltung'], 'de', self::DOMAIN);
        $translator->addResource('array', ['directory.title' => 'Eigene Anwendung'], 'de', 'messages');

        self::assertSame('Benutzerverwaltung', $translator->trans('directory.title', domain: self::DOMAIN));
        self::assertSame('Eigene Anwendung', $translator->trans('directory.title'));
        self::assertSame('de', $translator->getLocale());
        self::assertSame('Search', $translator->trans('directory.search', domain: self::DOMAIN));
    }

    #[DataProvider('locales')]
    public function testActualRecoveryEmailTemplatesRespectTheirExplicitLocale(string $locale, string $expectedLocale): void
    {
        // The worker has its own locale; the email must use the configured one.
        $translator = self::translator('en');
        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__.'/../templates', self::DOMAIN);
        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addExtension(new TranslationExtension($translator));
        $context = [
            'locale' => $locale,
            'reset_url' => 'https://accounts.example.test/reset-password/verify?token=synthetic-fixture',
            'expires_at' => new \DateTimeImmutable('2026-01-01T10:00:00+00:00'),
        ];
        $subject = $translator->trans('recovery.email.subject', domain: self::DOMAIN, locale: $expectedLocale);
        $heading = $translator->trans('recovery.email.eyebrow', domain: self::DOMAIN, locale: $expectedLocale);
        $html = $twig->render('@NovoraUserCenter/recovery/email.html.twig', $context);
        $text = $twig->render('@NovoraUserCenter/recovery/email.txt.twig', $context);
        self::assertStringContainsString($subject, $html);
        self::assertStringContainsString($subject, $text);
        self::assertStringContainsString($heading, $html);
        self::assertStringContainsString('lang="'.str_replace('_', '-', $locale).'"', $html);
        self::assertStringContainsString('2026-01-01 10:00:00', $html);
        self::assertStringContainsString('2026-01-01 10:00:00', $text);
        self::assertStringNotContainsString('recovery.email.', $html);
        self::assertStringNotContainsString('recovery.email.', $text);
        self::assertSame('en', $translator->getLocale());
    }

    private static function translator(string $locale): Translator
    {
        $translator = new Translator($locale);
        $translator->setFallbackLocales(['en']);
        $translator->addLoader('xlf', new XliffFileLoader());
        foreach (['en', 'bg'] as $language) {
            $translator->addResource('xlf', __DIR__.'/../translations/NovoraUserCenter.'.$language.'.xlf', $language, self::DOMAIN);
        }

        return $translator;
    }
}
