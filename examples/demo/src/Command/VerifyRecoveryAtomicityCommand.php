<?php

declare(strict_types=1);

namespace Novora\Demo\Command;

use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Novora\UserCenterBundle\Recovery\RecoveryOutboxSchema;
use Novora\UserCenterBundle\Recovery\RecoveryRequest;
use Novora\UserCenterBundle\Recovery\RecoveryService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Disposable demo integration check; never register in a production application. */
#[AsCommand(name: 'demo:verify-recovery-atomicity', description: 'Verify real token/outbox rollback in the disposable SQLite demo.')]
final class VerifyRecoveryAtomicityCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $manager,
        private readonly RecoveryService $recovery,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('failure', InputArgument::REQUIRED, 'token or outbox');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $failure = $input->getArgument('failure');
        if (!in_array($failure, ['token', 'outbox'], true)) {
            return self::INVALID;
        }
        $connection = $this->manager->getConnection();
        if (0 !== (int) $connection->fetchOne('SELECT COUNT(*) FROM demo_reset_requests')
            || 0 !== (int) $connection->fetchOne('SELECT COUNT(*) FROM '.RecoveryOutboxSchema::TABLE)) {
            $output->writeln('Atomicity fixture requires an empty disposable recovery store.');

            return self::FAILURE;
        }
        // The trigger is temporary and visible only on this connection.
        // On the outbox path, the marker proves the real upstream token row
        // was written and visible in the very transaction inserting the outbox.
        $trigger = 'token' === $failure
            ? "CREATE TEMP TRIGGER novora_fixture_abort AFTER INSERT ON demo_reset_requests BEGIN SELECT RAISE(ABORT, 'novora_fixture_token'); END"
            : 'CREATE TEMP TRIGGER novora_fixture_abort AFTER INSERT ON '.RecoveryOutboxSchema::TABLE." WHEN NEW.payload IS NOT NULL AND (SELECT COUNT(*) FROM demo_reset_requests) = 1 BEGIN SELECT RAISE(ABORT, 'novora_fixture_outbox'); END";
        $connection->executeStatement($trigger);
        $failedAsExpected = false;
        try {
            $this->recovery->issueRequest(new RecoveryRequest('viewer@example.test'));
        } catch (DriverException $exception) {
            $failedAsExpected = str_contains($exception->getMessage(), 'novora_fixture_'.$failure);
        } finally {
            $connection->executeStatement('DROP TRIGGER novora_fixture_abort');
        }
        if (!$failedAsExpected || $connection->isTransactionActive()
            || 0 !== (int) $connection->fetchOne('SELECT COUNT(*) FROM demo_reset_requests')
            || 0 !== (int) $connection->fetchOne('SELECT COUNT(*) FROM '.RecoveryOutboxSchema::TABLE)) {
            $output->writeln('Atomic rollback failed.');

            return self::FAILURE;
        }
        $output->writeln('Actual SymfonyCasts token and outbox rollback verified: '.$failure);

        return self::SUCCESS;
    }
}
