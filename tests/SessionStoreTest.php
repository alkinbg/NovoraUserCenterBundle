<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Tests;

use Doctrine\DBAL\Connection;
use Novora\UserCenterBundle\Activity\ActivityIdentity;
use Novora\UserCenterBundle\Maintenance\RetentionBatch;
use Novora\UserCenterBundle\Session\SessionClient;
use Novora\UserCenterBundle\Session\SessionConfiguration;
use Novora\UserCenterBundle\Session\SessionSchema;
use Novora\UserCenterBundle\Session\SessionStore;
use Novora\UserCenterBundle\Tests\Fixtures\DatabaseFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SessionStoreTest extends TestCase
{
    private DatabaseFixture $database;
    private Connection $connection;
    private SessionStore $store;
    private SessionConfiguration $configuration;
    private SessionClient $client;

    protected function setUp(): void
    {
        $this->database = new DatabaseFixture([SessionSchema::TABLE]);
        $this->connection = $this->database->connection;
        $this->configuration = new SessionConfiguration('fixture', 'main', 120, 600, 30, 2);
        $schema = new SessionSchema($this->connection);
        $schema->install();
        $schema->install();
        $this->store = new SessionStore($this->connection, $this->configuration);
        $this->client = new SessionClient('Chrome', 'Windows', 'Desktop');
    }

    protected function tearDown(): void
    {
        $this->database->close();
    }

    public function testRegistrationUsesDistinctReferencesAndPseudonymousIdentity(): void
    {
        $a = $this->store->register('Account-A', $this->client, 1000);
        $b = $this->store->register('Account-A', $this->client, 1001);
        $c = $this->store->register('account-a', $this->client, 1002);
        self::assertNotSame($a->reference, $b->reference);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $a->reference);
        self::assertSame(ActivityIdentity::key('Account-A'), $a->subjectKey);
        self::assertSame(1600, $a->expiresAt);
        self::assertEquals([$b, $a], $this->store->forSubject('Account-A', 1002));
        self::assertEquals([$c], $this->store->forSubject('account-a', 1002));
        $rows = $this->connection->fetchAllAssociative('SELECT * FROM novora_uc_sessions');
        self::assertStringNotContainsString('Account-A', json_encode($rows, JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey('session_id', $rows[0]);
        self::assertArrayNotHasKey('user_agent', $rows[0]);
        self::assertArrayNotHasKey('ip_address', $rows[0]);
    }

    public function testActivityIsMonotonicThrottledAndCannotExtendAbsoluteExpiry(): void
    {
        $session = $this->store->register('1', $this->client, 1000);
        $this->store->touch($session, 1029);
        self::assertSame(1000, $this->store->findActive($session->reference, 1029)?->lastSeen);
        $this->store->touch($session, 1030);
        self::assertSame(1030, $this->store->findActive($session->reference, 1030)?->lastSeen);
        $this->store->touch($session, 1010);
        self::assertSame(1030, $this->store->findActive($session->reference, 1030)?->lastSeen);
        self::assertNotNull($this->store->findActive($session->reference, 1149));
        self::assertNull($this->store->findActive($session->reference, 1150));
        $this->store->touch($session, 1150);
        self::assertNull($this->store->findActive($session->reference, 1150));

        $long = $this->store->register('2', $this->client, 2000);
        for ($now = 2060; $now <= 2540; $now += 60) {
            $fresh = $this->store->findActive($long->reference, $now);
            self::assertNotNull($fresh);
            $this->store->touch($fresh, $now);
        }
        self::assertNotNull($this->store->findActive($long->reference, 2599));
        self::assertNull($this->store->findActive($long->reference, 2600));
    }

    public function testRevocationIsSubjectAndSourceScopedAndBulkExcludesCurrent(): void
    {
        $now = 1000;
        $current = $this->store->register('1', $this->client, $now);
        $other = $this->store->register('1', $this->client, $now);
        $third = $this->store->register('1', $this->client, $now);
        $fourth = $this->store->register('1', $this->client, $now);
        $victim = $this->store->register('2', $this->client, $now);
        $separate = new SessionStore($this->connection, new SessionConfiguration('separate', 'main'));
        $foreign = $separate->register('1', $this->client, $now);

        self::assertCount(2, $this->store->forSubject('1', $now));
        self::assertSame(0, $this->store->revoke('1', $victim->reference, $current->reference, $now));
        self::assertSame(0, $this->store->revoke('1', $foreign->reference, $current->reference, $now));
        self::assertSame(1, $this->store->revoke('1', $other->reference, $current->reference, $now));
        self::assertSame(0, $this->store->revoke('1', $other->reference, $current->reference, $now));
        self::assertNull($this->store->findActive($other->reference, $now));
        $this->store->touch($other, $now + 30);
        self::assertNull($this->store->findActive($other->reference, $now + 30));

        self::assertSame(2, $this->store->revokeOthers('1', $current->reference, $now));
        self::assertEquals([$current], $this->store->forSubject('1', $now));
        self::assertNull($this->store->findActive($third->reference, $now));
        self::assertNull($this->store->findActive($fourth->reference, $now));
        self::assertNotNull($this->store->findActive($victim->reference, $now));
        self::assertNotNull($separate->findActive($foreign->reference, $now));

        self::assertSame(3, $this->store->purge($now, new RetentionBatch(1)));
        self::assertNull($this->store->findActive($other->reference, $now));
        self::assertSame(1, $this->store->forget('1'));
        self::assertNull($this->store->findActive($current->reference, $now));
        self::assertNotNull($separate->findActive($foreign->reference, $now));
    }

    public function testCannotRevokeCurrentSessionThroughOtherSessionAction(): void
    {
        $current = $this->store->register('1', $this->client, 1000);
        $this->expectException(\InvalidArgumentException::class);

        $this->store->revoke('1', $current->reference, $current->reference, 1001);
    }

    public function testRegistryCannotJoinAnApplicationTransaction(): void
    {
        $record = $this->store->register('1', $this->client, 1000);
        $this->connection->beginTransaction();

        try {
            $this->expectException(\LogicException::class);
            $this->store->findActive($record->reference, 1000);
        } finally {
            $this->connection->rollBack();
        }
    }

    /** @return iterable<string, array{?string, string, string, string}> */
    public static function clients(): iterable
    {
        yield 'Edge desktop' => ['Mozilla/5.0 (Windows NT 10.0) Chrome/120.0 Safari/537.36 Edg/120.0', 'Edge', 'Windows', 'Desktop'];
        yield 'Firefox mobile' => ['Mozilla/5.0 (Android 14; Mobile) Firefox/120.0', 'Firefox', 'Android', 'Mobile'];
        yield 'iPad' => ['Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) Mobile/15E148 Safari/604.1', 'Safari', 'iOS', 'Tablet'];
        yield 'unknown' => [null, 'Unknown', 'Unknown', 'Unknown'];
        yield 'untrusted arbitrary string' => ['<script>fixture</script>', 'Unknown', 'Unknown', 'Unknown'];
    }

    #[DataProvider('clients')]
    public function testClientLabelsAreBounded(?string $agent, string $browser, string $platform, string $device): void
    {
        self::assertEquals(new SessionClient($browser, $platform, $device), SessionClient::fromUserAgent($agent));
    }

    public function testInvalidConfiguration(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SessionConfiguration('fixture', 'main', 60, 600, 60);
    }
}
