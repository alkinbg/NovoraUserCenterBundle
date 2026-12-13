<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Command;

use Novora\UserCenterBundle\Maintenance\RetentionBatch;
use Novora\UserCenterBundle\Recovery\RecoveryDeliveryWorker;
use Novora\UserCenterBundle\Recovery\RecoveryOutboxSchema;
use Novora\UserCenterBundle\Recovery\RecoveryOutboxStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'novora:recovery:outbox', description: 'Install, deliver or purge committed password recovery outbox entries.')]
final class RecoveryOutboxCommand extends Command
{
    public function __construct(
        private readonly RecoveryOutboxSchema $schema,
        private readonly RecoveryOutboxStore $outbox,
        private readonly RecoveryDeliveryWorker $worker,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        PurgeOptions::configure($this);
        $this->addArgument('operation', InputArgument::REQUIRED, 'install, deliver, or purge');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum entries per delivery run (1-100)', '20');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $operation = $input->getArgument('operation');
        if ('install' === $operation) {
            $this->schema->install();
            $io->success('Recovery outbox installed. Existing tables were not modified.');

            return self::SUCCESS;
        }
        if ('purge' === $operation) {
            return PurgeOptions::execute($input, $io, $this->outbox->purge(...));
        }
        $limit = filter_var($input->getOption('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        if ('deliver' !== $operation || false === $limit) {
            $io->error('Use install, deliver --limit=20, or purge.');

            return self::INVALID;
        }

        $processed = 0;
        $failures = 0;
        for ($i = 0; $i < $limit; ++$i) {
            $result = $this->worker->process(time());
            if (null === $result) {
                break;
            }
            ++$processed;
            if (!$result) {
                ++$failures;
            }
        }
        // Never drain an unbounded maintenance backlog before delivering mail.
        $this->outbox->purge(time(), new RetentionBatch(singlePass: true));
        $io->writeln(sprintf('Handled %d outbox entries; %d failed attempts.', $processed, $failures));

        return 0 === $failures ? self::SUCCESS : self::FAILURE;
    }
}
