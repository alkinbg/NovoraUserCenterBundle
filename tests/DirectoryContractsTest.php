<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Novora\UserCenterBundle\Directory\Column;
use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\DirectoryPage;
use Novora\UserCenterBundle\Directory\DirectoryQuery;
use Novora\UserCenterBundle\Directory\UserRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DirectoryContractsTest extends TestCase
{
    /** @return iterable<string, array{string, array<array-key, mixed>}> */
    public static function invalidRecords(): iterable
    {
        yield 'empty identifier' => ['', []];
        yield 'oversized identifier' => [str_repeat('a', 257), []];
        yield 'NUL identifier' => ["invalid\0id", []];
        yield 'invalid UTF-8 identifier' => ["\xFF", []];
        yield 'entity object' => ['1', ['name' => new \stdClass()]];
        yield 'nested array' => ['1', ['roles' => [['ROLE_USER']]]];
        yield 'associative list' => ['1', ['roles' => ['role' => 'ROLE_USER']]];
        yield 'numeric field key' => ['1', [123 => 'value']];
    }

    #[DataProvider('invalidRecords')]
    public function testUnsafeRecordIsRejected(string $id, array $values): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new UserRecord($id, $values);
    }

    public function testRecordPreservesSupportedDisplayTypes(): void
    {
        $date = new \DateTimeImmutable('2026-01-01T10:00:00+00:00');
        $values = ['name' => 'Example', 'enabled' => false, 'roles' => ['ROLE_USER'], 'date' => $date, 'optional' => null, 'count' => 4];
        $record = new UserRecord('stable-id', $values);

        self::assertSame($values, $record->values);
    }

    /** @return iterable<string, array{string, string, bool, bool}> */
    public static function invalidColumns(): iterable
    {
        yield 'blank label' => ['', 'text', false, false];
        yield 'unsupported type' => ['Label', 'object', false, false];
        yield 'non-text search' => ['Label', 'boolean', true, false];
        yield 'list sorting' => ['Label', 'list', false, true];
    }

    #[DataProvider('invalidColumns')]
    public function testInvalidColumnCapabilitiesAreRejected(string $label, string $type, bool $searchable, bool $sortable): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Column('value', 'value', $label, $type, $searchable, $sortable);
    }

    public function testDirectoryCannotUseOrdinaryUserRole(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new DirectoryConfiguration('ROLE_USER', ['name' => ['label' => 'Name']]);
    }

    public function testDirectoryCannotFilterStatusWithoutBooleanColumn(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', ['name' => ['label' => 'Name']], 25, 'name');
    }

    public function testPageOutsideResultSetIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new DirectoryPage([], 0, 2, 25);
    }

    public function testEmptyPageAndExactPageCount(): void
    {
        $page = new DirectoryPage([], 0, 1, 25);

        self::assertSame(1, $page->pageCount);
        self::assertSame(2, DirectoryPage::pageCountFor(50, 25));
        self::assertSame(3, DirectoryPage::pageCountFor(51, 25));
    }

    public function testNextPagePastOneMillionSurvivesQueryNormalization(): void
    {
        foreach ([1, 25, 100] as $size) {
            $config = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', ['name' => ['label' => 'Name']], $size);
            $current = new DirectoryPage([], 1000000 * $size + 1, 1000000, $size);
            $next = DirectoryQuery::fromInput(['page' => (string) ($current->page + 1)], $config);
            self::assertSame($current->pageCount, $next->page);
            self::assertSame(['page' => 1000001], $next->parameters());
        }
    }

    public function testLargestRepresentablePageHasAnIntegerOffset(): void
    {
        foreach ([1, 25, 100] as $size) {
            $config = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', ['name' => ['label' => 'Name']], $size);
            $last = DirectoryPage::pageCountFor(PHP_INT_MAX, $size);
            $query = DirectoryQuery::fromInput(['page' => (string) $last], $config);
            self::assertSame($last, $query->page);
            self::assertIsInt(($query->page - 1) * $size);
            $invalid = 1 === $size ? PHP_INT_MAX.'0' : (string) ($last + 1);
            foreach ([$invalid, '0', '-1', '1.5', '1e6', 'abc', ['2']] as $input) {
                self::assertSame(1, DirectoryQuery::fromInput(['page' => $input], $config)->page);
            }
        }
    }

    public function testDisabledSearchAndStatusCannotBeEnabledThroughRequestParameters(): void
    {
        $configuration = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', ['name' => ['label' => 'Name']]);
        $query = DirectoryQuery::fromInput(['q' => 'Example', 'status' => 'active', 'sort' => 'name', 'page' => '1000001'], $configuration);

        self::assertFalse($configuration->isSearchEnabled());
        self::assertSame('', $query->search);
        self::assertNull($query->enabled);
        self::assertNull($query->sort);
        self::assertSame(['page' => 1000001], $query->parameters());
    }

    public function testQueryParametersPreserveFalseStatusAndApprovedSorting(): void
    {
        $configuration = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', [
            'name' => ['label' => 'Name', 'searchable' => true, 'sortable' => true],
            'enabled' => ['label' => 'Status', 'type' => 'boolean'],
        ], 10, 'enabled');
        $query = DirectoryQuery::fromInput(['q' => ' Example ', 'status' => 'disabled', 'sort' => 'name', 'direction' => 'desc', 'page' => '2'], $configuration);

        self::assertFalse($query->enabled);
        self::assertSame(10, $query->pageSize);
        self::assertSame(['q' => 'Example', 'sort' => 'name', 'direction' => 'desc', 'status' => 'disabled', 'page' => 2], $query->parameters());
    }
}
