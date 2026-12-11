<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\DirectoryPage;
use Novora\UserCenterBundle\Directory\DirectoryQuery;
use Novora\UserCenterBundle\Directory\UserRecord;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\Translation\Loader\XliffFileLoader;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class DirectoryTemplatesTest extends TestCase
{
    public function testDisabledAccountAndEscapedCustomFieldAreRendered(): void
    {
        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__.'/../templates', 'NovoraUserCenter');
        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addGlobal('app', ['request' => ['locale' => 'en']]);
        $translator = new Translator('en');
        $translator->addLoader('xlf', new XliffFileLoader());
        $translator->addResource('xlf', __DIR__.'/../translations/NovoraUserCenter.en.xlf', 'en', 'NovoraUserCenter');
        $twig->addExtension(new TranslationExtension($translator));
        $twig->addFunction(new TwigFunction('path', static fn (string $name, array $parameters = []): string => '/'.$name.'?'.http_build_query($parameters)));
        $twig->addFunction(new TwigFunction('asset', static fn (string $path): string => '/'.$path));
        $configuration = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', [
            'name' => ['label' => 'Name', 'sortable' => true, 'searchable' => true],
            'status' => ['label' => 'Status', 'type' => 'boolean'],
            'roles' => ['label' => 'Roles', 'type' => 'list'],
        ], 25, 'status');
        $query = DirectoryQuery::fromInput(['status' => 'disabled'], $configuration);
        $record = new UserRecord('1', ['name' => '<script>alert(1)</script>', 'status' => false, 'roles' => ['ROLE_1', 'ROLE_2', 'ROLE_3', 'ROLE_4', 'ROLE_5']]);
        $html = $twig->render('@NovoraUserCenter/directory/index.html.twig', ['configuration' => $configuration, 'query' => $query, 'params' => $query->parameters(), 'page' => new DirectoryPage([$record], 1, 1, 25)]);
        self::assertStringContainsString('uc-status-disabled', $html);
        self::assertStringContainsString('<main>', $html);
        self::assertStringContainsString('aria-label="View account 1"', $html);
        self::assertStringContainsString('aria-describedby="uc-table-hint"', $html);
        self::assertStringContainsString('<details class="uc-table-details">', $html);
        self::assertStringContainsString('Show 5 items', $html);
        self::assertStringContainsString('ROLE_5', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringNotContainsString('<script>alert(1)</script>', $html);
        $detail = $twig->render('@NovoraUserCenter/directory/show.html.twig', ['configuration' => $configuration, 'record' => $record]);
        self::assertStringContainsString('uc-status-disabled', $detail);
        self::assertStringContainsString('<title>User profile</title>', $detail);
        self::assertStringNotContainsString('uc-table-details', $detail);
        self::assertStringContainsString('ROLE_5', $detail);
    }
}
