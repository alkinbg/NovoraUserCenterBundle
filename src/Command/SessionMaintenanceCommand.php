<?php

declare(strict_types=1);

namespace Novora\UserCenterBundle\Command;

use Novora\UserCenterBundle\Session\SessionSchema;
use Novora\UserCenterBundle\Session\SessionStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'novora:sessions:maintenance', description: 'Install the session registry, purge ended sessions, or revoke and forget an identity.')]
final class SessionMaintenanceCommand extends Command
{
    public function __construct(
        private readonly SessionSchema $schema,
        private readonly SessionStore $store,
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
            $io->success('Session registry installed. Existing tables were not modified.');
        } elseif ('purge' === $operation && null === $id) {
            return PurgeOptions::execute($input, $io, $this->store->purge(...));
        } elseif ('forget' === $operation && is_string($id) && '' !== $id) {
            $io->success(sprintf('Revoked and removed %d managed sessions.', $this->store->forget($id)));
        } else {
            $io->error('Use install, purge, or forget <user-id>.');

            return self::INVALID;
        }

        return self::SUCCESS;
    }
}
