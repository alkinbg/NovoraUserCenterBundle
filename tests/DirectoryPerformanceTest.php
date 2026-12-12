<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Novora\UserCenterBundle\Activity\ActivityConfiguration;
use Novora\UserCenterBundle\Activity\ActivityReader;
use Novora\UserCenterBundle\Activity\ActivitySchema;
use Novora\UserCenterBundle\Activity\ActivityStore;
use Novora\UserCenterBundle\Activity\ActivityType;
use Novora\UserCenterBundle\Directory\DirectoryAccess;
use Novora\UserCenterBundle\Directory\DirectoryConfiguration;
use Novora\UserCenterBundle\Directory\DirectoryQuery;
use Novora\UserCenterBundle\Directory\DoctrineUserDirectory;
use Novora\UserCenterBundle\SecurityCenter\SecurityCenterAccess;
use Novora\UserCenterBundle\SecurityCenter\SecurityCenterFilter;
use Novora\UserCenterBundle\SecurityCenter\SecurityCenterReader;
use Novora\UserCenterBundle\Tests\Fixtures\Account;
use Novora\UserCenterBundle\Tests\Fixtures\DatabaseFixture;
use Novora\UserCenterBundle\Tests\Fixtures\DatabaseQueryCounter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class DirectoryPerformanceTest extends TestCase
{
    public function testCleanupBatchesRecheckPresenceAfterAConcurrentRefresh(): void
    {
        $counter = new DatabaseQueryCounter();
        $dbal = new Configuration();
        $dbal->setMiddlewares([new Middleware($counter)]);
        $database = new DatabaseFixture([ActivitySchema::EVENTS, ActivitySchema::PRESENCE], $dbal);
        $writer = 'sqlite' === $database->engine ? $database->connection : $database->peer();

        try {
            $connection = $database->connection;
            (new ActivitySchema($connection))->install();
            $config = new ActivityConfiguration('fixture', ['main']);
            $store = new ActivityStore($connection, $config);
            $now = 3000000;
            $connection->transactional(static function () use ($connection, $config, $now): void {
                for ($i = 0; $i < 501; ++$i) {
                    $connection->insert(ActivitySchema::PRESENCE, [
                        'source' => 'fixture', 'subject_key' => sprintf('%064x', $i), 'last_seen' => $config->cutoff($now) - 1,
                    ]);
                }
            });
            $counter->beforeDelete = static function () use ($writer, $now): void {
                $writer->update(ActivitySchema::PRESENCE, ['last_seen' => $now], ['subject_key' => str_repeat('0', 64)]);
            };
            $counter->reset();
            self::assertSame(500, $store->purge($now));
            self::assertSame(3, $counter->deletes);
            self::assertSame($now, (int) $connection->fetchOne('SELECT last_seen FROM '.ActivitySchema::PRESENCE));
            self::assertSame(0, $store->purge($now));
        } finally {
            if ($writer !== $database->connection) {
                $writer->close();
            }
            $database->close();
        }
    }

    public function testBoundedProjectionAndBatchedPresenceAtScale(): void
    {
        $engine = getenv('NOVORA_TEST_DATABASE') ?: 'sqlite';
        if ('1' === getenv('NOVORA_MILLION_ACCOUNTS')) {
            self::assertContains($engine, ['mysql', 'mariadb', 'postgres']);
            $this->measureDirectory(100000);
            $this->measureDirectory(1000000);

            return;
        }

        $this->measureDirectory('sqlite' === $engine ? 10000 : 100000);
    }

    private function measureDirectory(int $size): void
    {
        $counter = new DatabaseQueryCounter();
        $dbal = new Configuration();
        $dbal->setMiddlewares([new Middleware($counter)]);
        $database = new DatabaseFixture(['accounts', ActivitySchema::EVENTS, ActivitySchema::PRESENCE], $dbal);

        try {
            $connection = $database->connection;
            $configuration = ORMSetup::createAttributeMetadataConfiguration([__DIR__.'/Fixtures'], true);
            if (method_exists($configuration, 'enableNativeLazyObjects')) {
                $configuration->enableNativeLazyObjects(true);
            }
            $manager = new EntityManager($connection, $configuration);
            (new SchemaTool($manager))->createSchema([$manager->getClassMetadata(Account::class)]);
            (new ActivitySchema($connection))->install();
            $connection->transactional(static function () use ($connection, $size): void {
                for ($start = 1; $start <= $size; $start += 250) {
                    $rows = [];
                    $parameters = [];
                    for ($id = $start; $id < min($start + 250, $size + 1); ++$id) {
                        $rows[] = 0 === $id % 2 ? '(?, ?, ?, FALSE, ?, ?)' : '(?, ?, ?, TRUE, ?, ?)';
                        array_push($parameters, $id, sprintf('fixture-%06d@example.test', $id), sprintf('Fixture %06d', $id), '["ROLE_USER"]', 'fixture-not-a-real-password');
                    }
                    $connection->executeStatement('INSERT INTO accounts (id, email, fullName, enabled, roles, passwordHash) VALUES '.implode(', ', $rows), $parameters);
                }
            });
            $registry = $this->createStub(ManagerRegistry::class);
            $registry->method('getManagerForClass')->willReturn($manager);
            $config = new DirectoryConfiguration('ROLE_USER_CENTER_ADMIN', [
                'email' => ['label' => 'Email', 'searchable' => true, 'sortable' => true],
                'name' => ['field' => 'fullName', 'label' => 'Name', 'searchable' => true],
                'status' => ['field' => 'enabled', 'label' => 'Status', 'type' => 'boolean'],
                'roles' => ['label' => 'Roles', 'type' => 'list'],
            ], 100, 'status');
            $directory = new DoctrineUserDirectory($registry, Account::class, $config);
            $activityConfig = new ActivityConfiguration('fixture', ['main'], historyLimit: 100);
            $activity = new ActivityStore($connection, $activityConfig);
            $reader = new ActivityReader($activity, $activityConfig, $directory, null);
            $now = time();
            for ($id = 1; $id <= 100; ++$id) {
                $activity->touch((string) $id, $now);
            }
            $actors = [];
            for ($id = 1; $id <= 100; ++$id) {
                $actors[] = (string) $id;
                $activity->record('101', ActivityType::ImpersonationStarted, $now - $id, (string) $id);
            }
            $counter->reset();
            self::assertSame($actors, array_column($reader->history('101', $now) ?? [], 'actor_id'));
            self::assertSame(2, $counter->queries, 'One history read and one scoped actor query.');
            self::assertSame(0, $manager->getUnitOfWork()->size());
            $counter->reset();
            self::assertSame([], $reader->history('102', $now));
            self::assertSame(1, $counter->queries);

            // Exercise exact boundaries on every engine without relying on elapsed time.
            foreach ([
                ['fixture-missing', 0, 1],
                ['fixture-00010', 10, 1],
                ['fixture-0001', 100, 1],
                ['fixture-000', 999, 2],
            ] as [$term, $matches, $statements]) {
                $counter->reset();
                $result = $directory->search(DirectoryQuery::fromInput(['q' => $term], $config));
                self::assertSame($statements, $counter->queries);
                self::assertSame($matches, $result->total);
                self::assertCount(min($matches, $config->pageSize), $result->items);
            }
            $counter->enabled = false;

            $cases = [
                'first_page' => [[], $size, '1'],
                'keyset_deep' => [[], $size, (string) ($size - 99)],
                'deep_page' => [['page' => intdiv($size, 100)], $size, (string) ($size - 99)],
                'substring' => [['q' => 'fixture-000'], 999, '1'],
                'keyset_substring' => [['q' => 'fixture-000'], 999, '1'],
            ];
            if ('1' === getenv('NOVORA_MILLION_ACCOUNTS')) {
                $cases['search_last'] = [['q' => sprintf('fixture-%06d@example.test', $size)], 1, (string) $size];
                $cases['search_absent'] = [['q' => 'fixture-missing'], 0, null];
            }
            $cases['sorted_active'] = [['sort' => 'email', 'direction' => 'desc', 'status' => 'active'], intdiv($size, 2), (string) ($size - 1)];
            $cases['sorted_active_indexed'] = $cases['sorted_active'];
            $expectedIds = array_map('strval', range($size - 1, $size - 199, -2));
            foreach ($cases as $label => [$input, $total, $first]) {
                if ('sorted_active_indexed' === $label) {
                    // Only the disposable fixture owns this table. Keep DDL outside the samples.
                    $connection->executeStatement('CREATE INDEX fixture_active_email ON accounts (enabled, email DESC, id ASC)');
                }
                if (str_starts_with($label, 'sorted_active')) {
                    // Avoid comparing stale bulk-load estimates with post-index statistics.
                    if ('postgres' === $database->engine) {
                        $connection->executeStatement('ANALYZE accounts');
                    } elseif ('sqlite' !== $database->engine) {
                        $status = $connection->fetchAllAssociative('ANALYZE TABLE accounts');
                        self::assertSame('OK', $status[array_key_last($status)]['Msg_text']);
                    }
                }
                $query = DirectoryQuery::fromInput($input, $config);
                // Warm the ORM metadata and query compilation before measuring.
                $keyset = str_starts_with($label, 'keyset_');
                $cursor = 'keyset_deep' === $label ? (string) ($size - 100) : null;
                $expectedItems = min($total, $config->pageSize);
                $needsCount = !$keyset && ('' === $query->search || $total > $config->pageSize);
                $expectedQueries = 1 + (int) $needsCount + (int) ($expectedItems > 0);
                $load = $keyset ? static fn () => $directory->slice($query, $cursor) : static fn () => $directory->search($query);
                $reader->presence($load()->items, $now);
                $samples = [];
                $peak = 0;
                for ($sample = 0; $sample < 20; ++$sample) {
                    $counter->reset();
                    $baseline = memory_get_usage();
                    memory_reset_peak_usage();
                    $started = hrtime(true);
                    $page = $load();
                    $presence = $reader->presence($page->items, $now);
                    $samples[] = (hrtime(true) - $started) / 1000000;
                    $peak = max($peak, memory_get_peak_usage() - $baseline);
                    self::assertSame($expectedQueries, $counter->queries);
                    if ('keyset_substring' === $label) {
                        self::assertNull($page->previous);
                        self::assertSame('100', $page->next);
                    } elseif ($keyset) {
                        self::assertNull($page->next);
                        self::assertSame($first, $page->previous);
                        self::assertSame((string) $size, $page->items[99]->id);
                    } else {
                        self::assertSame($total, $page->total);
                    }
                    self::assertCount($expectedItems, $page->items);
                    self::assertSame($first, $page->items[0]->id ?? null);
                    self::assertNotNull($presence);
                    self::assertCount($expectedItems, $presence);
                    self::assertSame(0, $manager->getUnitOfWork()->size(), 'Scalar projection must not hydrate managed entities.');
                    if (str_starts_with($label, 'sorted_active')) {
                        self::assertSame($expectedIds, array_column($page->items, 'id'));
                    }
                    if ('first_page' === $label) {
                        self::assertSame(['status' => 'online', 'last_seen' => $now], $presence['1']);
                    }
                    unset($page, $presence);
                }
                sort($samples, SORT_NUMERIC);
                self::assertLessThan(16 * 1024 * 1024, $peak, 'Bounded incremental PHP memory budget for the fixture projection.');
                printf("\nNOVORA_PERF %s rows=%d scenario=%s queries=%d p50_ms=%.2f p95_ms=%.2f peak_extra_kib=%.1f\n",
                    $database->engine, $size, $label, $counter->queries, ($samples[9] + $samples[10]) / 2, $samples[18], $peak / 1024);
                $counter->enabled = false;
                if ('1' === getenv('NOVORA_MILLION_ACCOUNTS') && str_starts_with($label, 'sorted_active')) {
                    $this->measureSortCosts($connection, $database->engine, $size, $label);
                }
            }
            $connection->createSchemaManager()->dropIndex('fixture_active_email', 'accounts');
            $counter->reset();
            self::assertSame((string) $size, $directory->find((string) $size)?->id);
            self::assertSame(1, $counter->queries);
            $counter->enabled = false;
            $authorization = $this->createStub(AuthorizationCheckerInterface::class);
            $authorization->method('isGranted')->willReturnCallback(static fn (string $attribute): bool => in_array($attribute, ['IS_AUTHENTICATED_FULLY', 'ROLE_USER_CENTER_ADMIN', 'ROLE_USER_CENTER_SECURITY'], true));
            $access = new SecurityCenterAccess(new DirectoryAccess($config, $authorization), $authorization, null);
            $center = new SecurityCenterReader($config, $directory, $access, null, null, null, 10, null);
            $counter->reset();
            $sections = $center->read(SecurityCenterFilter::fromInput([]), null, $now);
            self::assertSame(['total' => $size, 'active' => intdiv($size, 2), 'disabled' => intdiv($size, 2)], $sections['accounts']['data']);
            printf("\nNOVORA_SUMMARY %s rows=%d queries=%d\n", $database->engine, $size, $counter->queries);
            self::assertSame(1, $counter->queries);
            $counter->enabled = false;
            if ('1' === getenv('NOVORA_MILLION_ACCOUNTS')) {
                $this->measurePageCosts($connection, $database->engine, $size);
            }
            $manager->close();
        } finally {
            $database->close();
        }
    }

    private function measureSortCosts(Connection $connection, string $engine, int $size, string $scenario): void
    {
        // Equivalent standalone probes isolate count and page costs from the ORM measurement.
        $queries = [
            'count' => 'SELECT COUNT(id) FROM accounts WHERE enabled = TRUE',
            'page' => 'SELECT id, email, fullName, enabled, roles FROM accounts WHERE enabled = TRUE ORDER BY email DESC, id ASC LIMIT 100',
        ];
        $expected = range($size - 1, $size - 199, -2);
        foreach ($queries as $part => $sql) {
            $plan = $connection->fetchAllAssociative('EXPLAIN '.$sql);
            $times = [];
            for ($round = 0; $round <= 20; ++$round) {
                $started = hrtime(true);
                $rows = $connection->fetchAllNumeric($sql);
                $elapsed = (hrtime(true) - $started) / 1000000;
                if ('count' === $part) {
                    self::assertSame(intdiv($size, 2), (int) $rows[0][0]);
                } else {
                    self::assertSame($expected, array_map('intval', array_column($rows, 0)));
                }
                if ($round > 0) {
                    $times[] = $elapsed;
                }
            }
            sort($times, SORT_NUMERIC);
            printf("\nNOVORA_SORT %s rows=%d scenario=%s part=%s p50_ms=%.2f p95_ms=%.2f plan=%s\n",
                $engine, $size, $scenario, $part, ($times[9] + $times[10]) / 2, $times[18], json_encode($plan, JSON_THROW_ON_ERROR));
        }
    }

    private function measurePageCosts(Connection $connection, string $engine, int $size): void
    {
        // The synthetic IDs are contiguous. Both reads must return the same final 100 IDs.
        $cursor = $size - 100;
        $expected = range($cursor + 1, $size);
        $projection = 'SELECT id, email, fullName, enabled, roles FROM accounts';
        $cases = [
            'count' => ['SELECT COUNT(id) FROM accounts', []],
            'offset' => [$projection.' ORDER BY id ASC LIMIT 100 OFFSET ?', [$cursor]],
            'keyset' => [$projection.' WHERE id > ? ORDER BY id ASC LIMIT 100', [$cursor]],
        ];
        $samples = [];
        for ($round = 0; $round <= 20; ++$round) {
            // Warm up once, then alternate the order to reduce cache-order bias.
            $order = 0 === $round % 2 ? $cases : array_reverse($cases, true);
            foreach ($order as $label => [$sql, $params]) {
                $started = hrtime(true);
                $rows = $connection->executeQuery($sql, $params, [] === $params ? [] : [\Doctrine\DBAL\ParameterType::INTEGER])->fetchAllNumeric();
                $elapsed = (hrtime(true) - $started) / 1000000;
                if ('count' === $label) {
                    self::assertSame($size, (int) $rows[0][0]);
                } else {
                    self::assertSame($expected, array_map('intval', array_column($rows, 0)));
                }
                if ($round > 0) {
                    $samples[$label][] = $elapsed;
                }
            }
        }
        foreach ($samples as $label => $times) {
            sort($times, SORT_NUMERIC);
            printf("\nNOVORA_SQL %s rows=%d scenario=%s p50_ms=%.2f p95_ms=%.2f\n",
                $engine, $size, $label, ($times[9] + $times[10]) / 2, $times[18]);
        }
    }
}
