<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Command;

use Novora\UserCenterBundle\Risk\RiskSchema;
use Novora\UserCenterBundle\Risk\RiskStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'novora:risk:maintenance', description: 'Install risk tables, purge expired risk records, or forget account-linked risk data.')]
final class RiskMaintenanceCommand extends Command
{
    public function __construct(
        private readonly RiskSchema $schema,
        private readonly RiskStore $store,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        PurgeOptions::configure($this);
        $this->addArgument('operation', InputArgument::REQUIRED, 'install, purge, or forget');
        $this->addArgument('user-id', InputArgument::OPTIONAL, 'Stable directory ID for forget');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $operation = $input->getArgument('operation');
        $id = $input->getArgument('user-id');
        if ('install' === $operation && null === $id) {
            $this->schema->install();
            $io->success('Risk tables installed. Existing tables were not modified.');
        } elseif ('purge' === $operation && null === $id) {
            return PurgeOptions::execute($input, $io, $this->store->purge(...));
        } elseif ('forget' === $operation && is_string($id) && '' !== $id) {
            $io->success(sprintf('Removed %d account-linked risk records.', $this->store->forget($id)));
        } else {
            $io->error('Use install, purge, or forget <user-id>.');

            return self::INVALID;
        }

        return self::SUCCESS;
    }
}
