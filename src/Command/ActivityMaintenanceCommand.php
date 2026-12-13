<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Command;

use Novora\UserCenterBundle\Activity\ActivitySchema;
use Novora\UserCenterBundle\Activity\ActivityStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'novora:activity:maintenance', description: 'Install activity tables, purge expired activity, or forget an identity.')]
final class ActivityMaintenanceCommand extends Command
{
    public function __construct(
        private readonly ActivitySchema $schema,
        private readonly ActivityStore $store,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        PurgeOptions::configure($this);
        $this
            ->addArgument('operation', InputArgument::REQUIRED, 'install, purge, or forget')
            ->addArgument('user-id', InputArgument::OPTIONAL, 'Stable directory ID for the forget operation')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $operation = $input->getArgument('operation');
        $id = $input->getArgument('user-id');
        if ('install' === $operation && null === $id) {
            $this->schema->install();
            $io->success('Activity tables installed. Existing tables were not modified.');
        } elseif ('purge' === $operation && null === $id) {
            return PurgeOptions::execute($input, $io, $this->store->purge(...));
        } elseif ('forget' === $operation && is_string($id) && '' !== $id) {
            $io->success(sprintf('Removed %d activity rows for the selected identity.', $this->store->forget($id)));
        } else {
            $io->error('Use install, purge, or forget <user-id>.');

            return self::INVALID;
        }

        return self::SUCCESS;
    }
}
