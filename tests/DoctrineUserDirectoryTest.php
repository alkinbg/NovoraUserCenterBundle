<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\DirectoryQuery;
use Novora\UserCenterBundle\Directory\DoctrineUserDirectory;
use Novora\UserCenterBundle\Tests\Fixtures\Account;
use Novora\UserCenterBundle\Tests\Fixtures\AccountVisibilityFilter;
use Novora\UserCenterBundle\Tests\Fixtures\DatabaseFixture;
use Novora\UserCenterBundle\Tests\Fixtures\Employee;
use Novora\UserCenterBundle\Tests\Fixtures\GuidAccount;
use Novora\UserCenterBundle\Tests\Fixtures\UnsignedAccount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DoctrineUserDirectoryTest extends TestCase
{
    private EntityManager $manager;
    private ManagerRegistry $registry;
    private DatabaseFixture $database;

    protected function setUp(): void
    {
        $this->database = new DatabaseFixture(['accounts', 'staff_directory', 'guid_accounts', 'unsigned_accounts']);
        $connection = $this->database->connection;
        $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__.'/Fixtures'], true);
        // Doctrine ORM 3.4+ supports PHP 8.4 native lazy objects; ORM 3.3 uses the legacy strategy.
        if (method_exists($configuration, 'enableNativeLazyObjects')) {
            $configuration->enableNativeLazyObjects(true);
        }
        $this->manager = new EntityManager($connection, $configuration);
        (new SchemaTool($this->manager))->createSchema([$this->manager->getClassMetadata(Account::class), $this->manager->getClassMetadata(Employee::class), $this->manager->getClassMetadata(GuidAccount::class)]);
        $this->registry = $this->createStub(ManagerRegistry::class);
        $this->registry->method('getManagerForClass')->willReturn($this->manager);
        foreach ([
            new Account(1, 'alice@example.test', 'Alice', true, ['ROLE_USER']),
            new Account(2, 'bob@example.test', 'Bob', false, ['ROLE_USER']),
            new Account(3, 'percent@example.test', '100% literal', true, ['ROLE_ADMIN']),
            new Employee('bd977ca9-946f-4ad0-91ce-135dd1c39380', '10482', 'Maria Petrova', true, 'Logistics'),
            new GuidAccount('bd977ca9-946f-4ad0-91ce-135dd1c39380', 'Synthetic account'),
            new GuidAccount('aa977ca9-946f-4ad0-91ce-135dd1c39381', 'Literal %_!'),
        ] as $entity) {
            $this->manager->persist($entity);
        }
        $this->manager->flush();
        $this->manager->clear();
    }

    protected function tearDown(): void
    {
        $this->manager->close();
        $this->database->close();
    }

    public function testBatchVisibilityRespectsHostFiltersLikeExactLookup(): void
    {
        $config = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', ['email' => ['label' => 'Email']]);
        $directory = new DoctrineUserDirectory($this->registry, Account::class, $config);
        $this->manager->getConfiguration()->addFilter('account_scope', AccountVisibilityFilter::class);
        self::assertSame('2', $directory->find('2')?->id);
        $this->manager->getFilters()->enable('account_scope');
        self::assertNull($directory->find('2'));
        self::assertSame(['1'], $directory->visibleIds(['1', '2', '3']));
        self::assertSame(['1'], array_column($directory->slice(DirectoryQuery::fromInput([], $config))->items, 'id'));
        $this->manager->getFilters()->disable('account_scope');
        self::assertEqualsCanonicalizing(['1', '2', '3'], $directory->visibleIds(['1', '2', '3']));
    }

    public function testKeysetUsesExclusiveBoundariesInBothDirectionsAndPreservesFilters(): void
    {
        $config = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', [
            'name' => ['field' => 'fullName', 'label' => 'Name', 'searchable' => true, 'sortable' => true],
            'enabled' => ['label' => 'Status', 'type' => 'boolean'],
        ], 1, 'enabled', keysetPagination: true);
        $directory = new DoctrineUserDirectory($this->registry, Account::class, $config);
        $query = DirectoryQuery::fromInput([], $config);
        $first = $directory->slice($query);
        self::assertNull($first->previous);
        self::assertSame('1', $first->next);
        $middle = $directory->slice($query, $first->next);
        self::assertSame('2', $middle->items[0]->id);
        $last = $directory->slice($query, $middle->next);
        self::assertSame('3', $last->previous);
        self::assertNull($last->next);
        self::assertEquals($middle, $directory->slice($query, before: $last->previous));
        self::assertEquals($first, $directory->slice($query, before: $middle->previous));
        self::assertSame([], $directory->slice($query, '3')->items);
        self::assertNull($directory->slice($query, '01'));
        self::assertNull($directory->slice($query, '1', '2'));
        self::assertNull($directory->slice(DirectoryQuery::fromInput(['sort' => 'name'], $config)));
        $active = DirectoryQuery::fromInput(['status' => 'active'], $config);
        self::assertSame('3', $directory->slice($active, '1')->items[0]->id);
        $literal = DirectoryQuery::fromInput(['q' => '%'], $config);
        self::assertSame('3', $directory->slice($literal)->items[0]->id);
    }

    public function testSummaryDistinguishesUnconfiguredStatusFromAnEmptyDirectory(): void
    {
        $config = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', ['email' => ['label' => 'Email']]);
        $directory = new DoctrineUserDirectory($this->registry, Account::class, $config);
        self::assertSame(['total' => 3, 'active' => null, 'disabled' => null], $directory->accountSummary());

        $this->database->connection->executeStatement('DELETE FROM accounts');
        $config = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', [
            'status' => ['field' => 'enabled', 'label' => 'Status', 'type' => 'boolean'],
        ], statusColumn: 'status');
        $directory = new DoctrineUserDirectory($this->registry, Account::class, $config);
        self::assertSame(['total' => 0, 'active' => 0, 'disabled' => 0], $directory->accountSummary());
    }

    public function testIntegerDirectoryWithFiltersPaginationAndExplicitProjection(): void
    {
        $config = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', [
            'email' => ['label' => 'Email', 'searchable' => true, 'sortable' => true],
            'name' => ['field' => 'fullName', 'label' => 'Name', 'searchable' => true, 'sortable' => true],
            'status' => ['field' => 'enabled', 'label' => 'Status', 'type' => 'boolean'],
            'roles' => ['label' => 'Roles', 'type' => 'list'],
        ], 2, 'status');
        $directory = new DoctrineUserDirectory($this->registry, Account::class, $config);
        $page = $directory->search(DirectoryQuery::fromInput(['sort' => 'email', 'direction' => 'asc'], $config));
        self::assertSame(3, $page->total);
        self::assertCount(2, $page->items);
        self::assertSame('1', $page->items[0]->id);
        self::assertSame(['email', 'name', 'status', 'roles'], array_keys($page->items[0]->values));
        self::assertSame(['ROLE_USER'], $page->items[0]->values['roles']);
        self::assertTrue($page->items[0]->values['status']);
        $disabled = $directory->search(DirectoryQuery::fromInput(['status' => 'disabled'], $config));
        self::assertSame(1, $disabled->total);
        self::assertFalse($disabled->items[0]->values['status']);
        self::assertSame('2', $disabled->items[0]->id);
        $literal = $directory->search(DirectoryQuery::fromInput(['q' => '%'], $config));
        self::assertSame(1, $literal->total);
        self::assertSame('3', $literal->items[0]->id);
        self::assertSame(2, $directory->search(DirectoryQuery::fromInput(['page' => 999], $config))->page);
        $last = $directory->search(DirectoryQuery::fromInput(['page' => '1000001'], $config));
        self::assertSame(2, $last->page);
        self::assertSame('3', $last->items[0]->id);
        self::assertSame('Bob', $directory->find('2')?->values['name']);
        self::assertNull($directory->find('2 OR 1=1'));
        self::assertNull($directory->find('999999999999999999999'));
        self::assertNull($directory->find('999'));
        self::assertSame(['2'], $directory->visibleIds(['2', '2', '01', '999', 'invalid']));
        self::assertSame([], $directory->visibleIds([]));
        $this->expectException(\InvalidArgumentException::class);
        $directory->visibleIds(array_fill(0, 101, '1'));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function integerWidths(): iterable
    {
        yield 'smallint' => ['smallint', '32767', '65535'];
        yield 'integer' => ['integer', '2147483647', '4294967295'];
        yield 'bigint' => ['bigint', '9223372036854775807', '18446744073709551615'];
    }

    #[DataProvider('integerWidths')]
    public function testMappedIntegerBoundariesRoundTripThroughTheDirectory(string $type, string $signed, string $unsigned): void
    {
        $metadata = $this->manager->getClassMetadata(UnsignedAccount::class);
        $metadata->getFieldMapping('id')->type = $type;
        (new SchemaTool($this->manager))->createSchema([$metadata]);
        $maximum = in_array($this->database->engine, ['mysql', 'mariadb'], true) ? $unsigned : $signed;
        $this->database->connection->insert('unsigned_accounts', ['id' => $maximum, 'name' => 'Boundary']);
        $config = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', ['name' => ['label' => 'Name']]);
        $directory = new DoctrineUserDirectory($this->registry, UnsignedAccount::class, $config);
        $page = $directory->search(DirectoryQuery::fromInput([], $config));
        self::assertSame($maximum, $page->items[0]->id);
        self::assertSame($maximum, $directory->find($maximum)?->id);
        self::assertSame([$maximum], $directory->visibleIds([$maximum, '0'.$maximum, '18446744073709551616']));
        self::assertNull($directory->find('0'.$maximum));
        self::assertNull($directory->find('+'.$maximum));
        self::assertNull($directory->find('18446744073709551616'));
        if ('bigint' === $type && $maximum === $unsigned) {
            $adjacent = '18446744073709551614';
            $this->database->connection->insert('unsigned_accounts', ['id' => $adjacent, 'name' => 'Adjacent']);
            self::assertSame('Adjacent', $directory->find($adjacent)?->values['name']);
            self::assertSame([$maximum], array_column($directory->slice(DirectoryQuery::fromInput([], $config), $adjacent)->items, 'id'));
            self::assertSame('Boundary', $directory->find($maximum)?->values['name']);
        }
    }

    public function testEqualSortValuesUseAscendingIdsAcrossPageBoundaries(): void
    {
        $config = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', [
            'email' => ['label' => 'Email', 'sortable' => true],
            'enabled' => ['label' => 'Status', 'type' => 'boolean'],
        ], 1, 'enabled');
        $directory = new DoctrineUserDirectory($this->registry, Account::class, $config);
        $connection = $this->database->connection;
        $connection->update('accounts', ['email' => 'alice@example.test'], ['id' => 3]);
        foreach ([false, true] as $indexed) {
            if ($indexed) {
                $connection->executeStatement('CREATE INDEX fixture_active_email ON accounts (enabled, email DESC, id ASC)');
            }
            foreach ([1 => '1', 2 => '3'] as $page => $expected) {
                $query = DirectoryQuery::fromInput(['status' => 'active', 'sort' => 'email', 'direction' => 'desc', 'page' => $page], $config);
                $result = $directory->search($query);
                self::assertSame(2, $result->total);
                self::assertSame([$expected], array_column($result->items, 'id'));
            }
        }
    }

    public function testFirstSearchPageRetainsFilteredTotalsAndStableOrdering(): void
    {
        $config = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', [
            'email' => ['label' => 'Email', 'searchable' => true, 'sortable' => true],
            'enabled' => ['label' => 'Status', 'type' => 'boolean'],
        ], 2, 'enabled');
        $directory = new DoctrineUserDirectory($this->registry, Account::class, $config);
        $input = ['q' => '@EXAMPLE.TEST', 'sort' => 'email', 'direction' => 'desc'];
        $first = $directory->search(DirectoryQuery::fromInput($input, $config));
        self::assertSame(3, $first->total);
        self::assertSame(2, $first->pageCount);
        self::assertSame(['3', '2'], array_column($first->items, 'id'));
        $last = $directory->search(DirectoryQuery::fromInput($input + ['page' => 999], $config));
        self::assertSame(2, $last->page);
        self::assertSame(['1'], array_column($last->items, 'id'));
        $active = $directory->search(DirectoryQuery::fromInput($input + ['status' => 'active'], $config));
        self::assertSame(2, $active->total);
        self::assertSame(1, $active->pageCount);
        self::assertSame(['3', '1'], array_column($active->items, 'id'));
        $empty = $directory->search(DirectoryQuery::fromInput(['q' => 'missing', 'page' => 999], $config));
        self::assertSame(1, $empty->page);
        self::assertSame(0, $empty->total);
        self::assertSame([], $empty->items);
    }

    public function testNativeGuidCanBeSearchedAsLiteralText(): void
    {
        if ('postgres' === $this->database->engine) {
            self::assertSame('uuid', $this->manager->getConnection()->fetchOne('SELECT pg_typeof(id)::text FROM guid_accounts LIMIT 1'));
        }
        $config = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', [
            'id' => ['label' => 'ID', 'searchable' => true],
            'name' => ['label' => 'Name', 'searchable' => true],
        ], 1);
        $directory = new DoctrineUserDirectory($this->registry, GuidAccount::class, $config);

        $page = $directory->search(DirectoryQuery::fromInput(['q' => 'BD977CA9'], $config));
        self::assertSame(1, $page->total);
        self::assertSame('bd977ca9-946f-4ad0-91ce-135dd1c39380', $page->items[0]->id);
        self::assertSame('Synthetic account', $directory->find($page->items[0]->id)?->values['name']);
        self::assertNull($directory->find(strtoupper($page->items[0]->id)));
        self::assertSame([], $directory->visibleIds([strtoupper($page->items[0]->id), 'invalid']));
        self::assertSame([$page->items[0]->id], $directory->visibleIds([$page->items[0]->id, 'invalid']));
        self::assertSame(2, $directory->search(DirectoryQuery::fromInput(['q' => '977CA9'], $config))->total);
        self::assertSame(1, $directory->search(DirectoryQuery::fromInput(['q' => '%_!'], $config))->total);
        self::assertSame(0, $directory->search(DirectoryQuery::fromInput(['q' => '%missing'], $config))->total);
    }

    public function testUnicodeCaseInsensitiveSearchDoesNotChangeHostLower(): void
    {
        $connection = $this->manager->getConnection();
        $hostLower = $connection->fetchOne("SELECT LOWER('АЛКИН')");
        foreach ([
            new GuidAccount('aa977ca9-946f-4ad0-91ce-135dd1c39382', 'АЛКИН %_!'),
            new GuidAccount('aa977ca9-946f-4ad0-91ce-135dd1c39383', 'алкин друг'),
            new GuidAccount('aa977ca9-946f-4ad0-91ce-135dd1c39384', 'АлКиН 100X'),
            new GuidAccount('aa977ca9-946f-4ad0-91ce-135dd1c39385', 'Straße'),
        ] as $entity) {
            $this->manager->persist($entity);
        }
        $this->manager->flush();
        $this->manager->clear();
        $config = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', [
            'name' => ['label' => 'Name', 'searchable' => true],
        ], 1);
        $directory = new DoctrineUserDirectory($this->registry, GuidAccount::class, $config);

        foreach (['алкин', 'АЛКИН', 'АлКиН'] as $term) {
            $first = $directory->search(DirectoryQuery::fromInput(['q' => $term], $config));
            self::assertSame(3, $first->total);
            self::assertCount(1, $first->items);
            self::assertSame('АЛКИН %_!', $first->items[0]->values['name']);
            $page = $directory->search(DirectoryQuery::fromInput(['q' => $term, 'page' => 2], $config));
            self::assertSame(3, $page->total);
            self::assertSame(2, $page->page);
            self::assertSame('алкин друг', $page->items[0]->values['name']);
        }
        self::assertSame(0, $directory->search(DirectoryQuery::fromInput(['q' => str_repeat('я', 150)], $config))->total);
        $literal = $directory->search(DirectoryQuery::fromInput(['q' => 'алкин %_!'], $config));
        self::assertSame(1, $literal->total);
        self::assertSame('АЛКИН %_!', $literal->items[0]->values['name']);
        if ('sqlite' === $this->database->engine) {
            // Full Unicode folding is specific to the SQLite adapter.
            self::assertSame(1, $directory->search(DirectoryQuery::fromInput(['q' => 'STRASSE'], $config))->total);
        }
        self::assertSame(0, $directory->search(DirectoryQuery::fromInput(['q' => 'алкин_'], $config))->total);
        self::assertSame($hostLower, $connection->fetchOne("SELECT LOWER('АЛКИН')"));
    }

    public function testCompletelyDifferentMappedUserWithStringIdentifier(): void
    {
        $config = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', [
            'number' => ['field' => 'personnelNumber', 'label' => 'Number', 'searchable' => true],
            'name' => ['field' => 'displayName', 'label' => 'Name'],
            'department' => ['label' => 'Department'],
            'status' => ['field' => 'active', 'label' => 'Status', 'type' => 'boolean'],
        ], 25, 'status');
        $directory = new DoctrineUserDirectory($this->registry, Employee::class, $config);
        $page = $directory->search(DirectoryQuery::fromInput(['q' => '10482'], $config));
        self::assertSame(1, $page->total);
        self::assertSame('bd977ca9-946f-4ad0-91ce-135dd1c39380', $page->items[0]->id);
        self::assertSame('Logistics', $directory->find($page->items[0]->id)?->values['department']);
        self::assertNull($directory->find(strtoupper($page->items[0]->id)));
        self::assertSame([], $directory->visibleIds([strtoupper($page->items[0]->id), 'invalid']));
        self::assertSame([$page->items[0]->id], $directory->visibleIds([$page->items[0]->id, 'invalid']));
        self::assertNull($directory->find($page->items[0]->id.' '));
        self::assertNull($directory->find("invalid\0id"));
    }
}
