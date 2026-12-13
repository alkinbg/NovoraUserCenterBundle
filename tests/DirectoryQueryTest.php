<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Directory\Column;
use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\DirectoryQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DirectoryQueryTest extends TestCase
{
    public function testInputNormalizationUsesConfiguredColumnsOnly(): void
    {
        $config = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', ['name' => ['label' => 'Name', 'searchable' => true, 'sortable' => true]]);
        $query = DirectoryQuery::fromInput(['q' => 'a%_!', 'sort' => 'passwordHash', 'direction' => 'DESC;DROP', 'page' => ['1']], $config);
        self::assertSame('%a!%!_!!%', $query->searchPattern());
        self::assertNull($query->sort);
        self::assertSame('asc', $query->direction);
        self::assertSame(1, $query->page);
    }

    public function testSearchLimitCountsUnicodeCodePointsAndRejectsInvalidInput(): void
    {
        $config = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', ['name' => ['label' => 'Name', 'searchable' => true]]);
        foreach (['а', '𐐀', 'x'] as $letter) {
            $term = str_repeat($letter, 200);
            $query = DirectoryQuery::fromInput(['q' => $term], $config);
            self::assertFalse($query->invalidSearch);
            self::assertSame($term, $query->search);
            self::assertTrue(DirectoryQuery::fromInput(['q' => $term.$letter], $config)->invalidSearch);
        }
        foreach (["\0Alice", "Alice\0", "\xFF", ['bad']] as $invalid) {
            self::assertTrue(DirectoryQuery::fromInput(['q' => $invalid], $config)->invalidSearch);
        }
        self::assertFalse(DirectoryQuery::fromInput(['q' => '  '], $config)->invalidSearch);
    }

    public function testNulSearchIsRejectedBeforeReachingDatabase(): void
    {
        $config = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', ['name' => ['label' => 'Name', 'searchable' => true]]);
        self::assertSame('', DirectoryQuery::fromInput(['q' => "a\0b"], $config)->search);
    }

    /** @return iterable<string, array{string}> */
    public static function forbiddenFields(): iterable
    {
        yield 'password hash' => ['passwordHash'];
        yield 'reset token' => ['resetToken'];
        yield 'API key' => ['api_key'];
        yield 'SQL expression' => ['email;DROP'];
    }

    #[DataProvider('forbiddenFields')]
    public function testForbiddenFieldNames(string $field): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Column('value', $field, 'Value');
    }
}
