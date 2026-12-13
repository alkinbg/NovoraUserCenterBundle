<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Command;

use Novora\UserCenterBundle\Maintenance\RetentionBatch;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;

/** @internal Shared CLI controls for scheduled retention runs. */
final class PurgeOptions
{
    public static function configure(Command $command): void
    {
        $command->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Maximum rows per purge statement (1-500)', '250');
        $command->addOption('time-limit', null, InputOption::VALUE_REQUIRED, 'Purge budget in seconds, checked between batches (0-3600, 0 unlimited)', '30');
    }

    /** @param \Closure(int, RetentionBatch): int $purge */
    public static function execute(InputInterface $input, SymfonyStyle $io, \Closure $purge): int
    {
        $size = filter_var($input->getOption('batch-size'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
        $seconds = filter_var($input->getOption('time-limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3600]]);
        if (false === $size || false === $seconds) {
            $io->error('Expected --batch-size=1..500 and --time-limit=0..3600.');

            return Command::INVALID;
        }
        $batch = new RetentionBatch($size, $seconds);
        $deleted = $purge(time(), $batch);
        $io->writeln(sprintf('Deleted %d rows. %s', $deleted, $batch->summary()));
        if ($batch->timedOut()) {
            $io->warning('Purge time limit reached. Run purge again to continue.');

            return Command::FAILURE;
        }
        $io->success('Purge complete.');

        return Command::SUCCESS;
    }
}
