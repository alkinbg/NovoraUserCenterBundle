<?php

declare(strict_types=1);

namespace Novora\Demo\Command;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Novora\Demo\Entity\DemoAccount;
use Novora\Demo\Entity\DemoResetPasswordRequest;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

#[AsCommand(name: 'demo:seed', description: 'Create a disposable database with synthetic demo accounts.')]
final class SeedCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $manager,
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $password = getenv('DEMO_PASSWORD');
        if (false === $password || strlen($password) < 12) {
            $io->error('Set DEMO_PASSWORD to a local-only password of at least 12 characters.');

            return self::FAILURE;
        }

        // This demo is create-only: never drop, overwrite or modify an existing schema.
        if ($this->manager->getConnection()->createSchemaManager()->tablesExist(['demo_accounts'])) {
            $io->note('The demo table already exists. Existing data and passwords were not changed.');

            return self::SUCCESS;
        }

        $metadata = $this->manager->getClassMetadata(DemoAccount::class);
        (new SchemaTool($this->manager))->createSchema([$metadata, $this->manager->getClassMetadata(DemoResetPasswordRequest::class)]);

        // A demo-only sequence row is the serialization point for lifecycle writes.
        // Never reuse an account ID after deletion.
        $this->manager->getConnection()->executeStatement('CREATE TABLE demo_lifecycle_guard (id INTEGER PRIMARY KEY, next_id INTEGER NOT NULL)');
        $this->manager->getConnection()->executeStatement('INSERT INTO demo_lifecycle_guard (id, next_id) VALUES (1, 39)');

        $registered = new \DateTimeImmutable('2026-01-01T10:00:00+00:00');
        $admin = new DemoAccount(1, 'admin@example.test', 'Demo Administrator', 'Administration', ['ROLE_USER_CENTER_ADMIN', 'ROLE_USER_CENTER_EDITOR', 'ROLE_USER_CENTER_IMPERSONATOR', 'ROLE_USER_CENTER_ACTIVITY', 'ROLE_USER_CENTER_CREATOR', 'ROLE_USER_CENTER_ROLE_MANAGER', 'ROLE_USER_CENTER_STATUS_MANAGER', 'ROLE_USER_CENTER_DELETER', 'ROLE_USER_CENTER_SESSIONS_VIEW', 'ROLE_USER_CENTER_SESSIONS_REVOKE', 'ROLE_USER_CENTER_SECURITY', 'ROLE_USER_CENTER_RISK'], true, $registered);
        $viewer = new DemoAccount(2, 'viewer@example.test', 'Demo Viewer', 'Operations', ['ROLE_USER'], true, $registered);

        $directory = new DemoAccount(3, 'directory@example.test', 'Directory Administrator', 'Administration', ['ROLE_USER_CENTER_ADMIN'], true, $registered);

        foreach ([$admin, $viewer, $directory] as $account) {
            $account->setPasswordHash($this->passwordHasher->hashPassword($account, $password));
            $this->manager->persist($account);
        }

        $firstNames = ['Alex', 'Sam', 'Taylor', 'Jordan', 'Morgan', 'Robin', 'Casey', 'Jamie'];
        $lastNames = ['Example', 'Sample', 'Demo', 'Fixture', 'Test'];
        $departments = ['Engineering', 'Logistics', 'Support', 'Finance'];

        for ($id = 4; $id <= 38; ++$id) {
            $this->manager->persist(new DemoAccount(
                $id,
                sprintf('account%02d@example.test', $id),
                $firstNames[($id - 3) % count($firstNames)].' '.$lastNames[intdiv($id - 3, count($firstNames))],
                $departments[$id % count($departments)],
                ['ROLE_USER'],
                0 !== $id % 5,
                $registered->modify(sprintf('+%d days', $id)),
            ));
        }

        $this->manager->flush();
        $io->success('Created 38 synthetic accounts. Sign in as admin@example.test or viewer@example.test using the password you supplied.');

        return self::SUCCESS;
    }
}
