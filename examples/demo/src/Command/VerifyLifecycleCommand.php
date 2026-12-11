<?php

declare(strict_types=1);

namespace Novora\Demo\Command;

use Doctrine\ORM\EntityManagerInterface;
use Novora\Demo\Account\DemoCreateAccountCommand;
use Novora\Demo\Account\DemoLifecycleHandler;
use Novora\Demo\Account\DemoRolesCommand;
use Novora\Demo\Entity\DemoAccount;
use Novora\UserCenterBundle\Directory\UserRecord;
use Novora\UserCenterBundle\Lifecycle\LifecycleAction;
use Novora\UserCenterBundle\Lifecycle\LifecycleConflictException;
use Novora\UserCenterBundle\Lifecycle\LifecycleOperation;
use Novora\UserCenterBundle\Lifecycle\LifecycleTargetCommand;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/** Disposable demo integration check; invokes the real command handler without HTTP or forms. */
#[AsCommand(name: 'demo:verify-lifecycle-command', description: 'Verify fresh lifecycle permissions and command validation.')]
final class VerifyLifecycleCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $manager,
        private readonly DemoLifecycleHandler $handler,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('scenario', InputArgument::REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $scenario = $input->getArgument('scenario');
        if (!in_array($scenario, ['direct', 'actor-revoked', 'target-promoted', 'protected-admin', 'invalid-roles', 'invalid-create', 'weak-password'], true)) {
            return self::INVALID;
        }
        $actor = $this->manager->find(DemoAccount::class, 1);
        $target = $this->manager->find(DemoAccount::class, 4);
        $protected = $this->manager->find(DemoAccount::class, 3);
        if (!$actor instanceof DemoAccount || 'admin@example.test' !== $actor->getUserIdentifier()
            || !$target instanceof DemoAccount || 'account04@example.test' !== $target->getUserIdentifier()
            || !$protected instanceof DemoAccount || 'directory@example.test' !== $protected->getUserIdentifier()) {
            return self::FAILURE;
        }
        $connection = $this->manager->getConnection();
        $originalActorRoles = $connection->fetchOne('SELECT roles FROM demo_accounts WHERE id = 1');
        $originalTargetRoles = $connection->fetchOne('SELECT roles FROM demo_accounts WHERE id = 4');
        $count = (int) $connection->fetchOne('SELECT COUNT(*) FROM demo_accounts');
        $next = (int) $connection->fetchOne('SELECT next_id FROM demo_lifecycle_guard WHERE id = 1');
        $expectedDenial = 'direct' !== $scenario;
        $denied = false;
        $passed = false;

        try {
            if ('direct' === $scenario) {
                $id = $this->handler->execute($actor, new DemoRolesCommand('4', ['ROLE_DEMO_REPORTS']));
                $passed = '4' === $id && ['ROLE_DEMO_REPORTS'] === json_decode((string) $connection->fetchOne('SELECT roles FROM demo_accounts WHERE id = 4'), true);
            } elseif ('actor-revoked' === $scenario || 'target-promoted' === $scenario) {
                $action = new LifecycleAction(LifecycleOperation::Disable, new UserRecord('4', []));
                if (!$this->handler->canPerform($actor, $action)) {
                    return self::FAILURE;
                }
                // Simulate a change committed after authorization/GET but
                // before the write transaction acquires its serialization lock.
                if ('actor-revoked' === $scenario) {
                    $connection->update('demo_accounts', ['roles' => '["ROLE_USER"]'], ['id' => 1]);
                } else {
                    $connection->update('demo_accounts', ['roles' => '["ROLE_USER_CENTER_ADMIN"]'], ['id' => 4]);
                }
                $this->handler->execute($actor, new LifecycleTargetCommand(LifecycleOperation::Disable, '4'));
            } elseif ('protected-admin' === $scenario) {
                $this->handler->execute($actor, new LifecycleTargetCommand(LifecycleOperation::Disable, '3'));
            } elseif ('invalid-roles' === $scenario) {
                $this->handler->execute($actor, new DemoRolesCommand('4', ['ROLE_USER_CENTER_ADMIN']));
            } else {
                $this->handler->execute($actor, new DemoCreateAccountCommand(
                    'invalid-create' === $scenario ? 'not-an-email' : 'direct-fixture@example.test',
                    'Direct fixture',
                    'Engineering',
                    'weak-password' === $scenario ? 'short' : 'Synthetic-Fixture-Password-5831',
                ));
            }
        } catch (AccessDeniedException) {
            $denied = in_array($scenario, ['actor-revoked', 'target-promoted', 'protected-admin', 'invalid-roles'], true);
        } catch (LifecycleConflictException) {
            $denied = in_array($scenario, ['invalid-create', 'weak-password'], true);
        } finally {
            // Restore only the synthetic roles changed by this fixture.
            $connection->update('demo_accounts', ['roles' => $originalActorRoles], ['id' => 1]);
            $connection->update('demo_accounts', ['roles' => $originalTargetRoles], ['id' => 4]);
        }
        if (($expectedDenial ? !$denied : !$passed)
            || $connection->isTransactionActive()
            || 1 !== (int) $connection->fetchOne('SELECT enabled FROM demo_accounts WHERE id = 4')
            || 1 !== (int) $connection->fetchOne('SELECT enabled FROM demo_accounts WHERE id = 3')
            || $count !== (int) $connection->fetchOne('SELECT COUNT(*) FROM demo_accounts')
            || $next !== (int) $connection->fetchOne('SELECT next_id FROM demo_lifecycle_guard WHERE id = 1')) {
            $output->writeln('Lifecycle command fixture failed: '.$scenario);

            return self::FAILURE;
        }
        $output->writeln('Direct lifecycle command verified: '.$scenario);

        return self::SUCCESS;
    }
}
