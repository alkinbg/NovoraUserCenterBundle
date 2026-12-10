<?php

declare(strict_types=1);

namespace Novora\Demo\Session;

use Doctrine\ORM\EntityManagerInterface;
use Novora\Demo\Entity\DemoAccount;
use Novora\UserCenterBundle\Directory\UserRecord;
use Novora\UserCenterBundle\Session\SessionAccessPolicyInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/** The synthetic host does not allow administrative revocation of privileged accounts. */
final readonly class DemoSessionAccessPolicy implements SessionAccessPolicyInterface
{
    public function __construct(private EntityManagerInterface $manager)
    {
    }

    public function canView(UserInterface $actor, UserRecord $target): bool
    {
        return $actor instanceof DemoAccount && $actor->isEnabled()
            && in_array('ROLE_USER_CENTER_ADMIN', $actor->getRoles(), true)
            && null !== $this->account($target);
    }

    public function canRevoke(UserInterface $actor, UserRecord $target): bool
    {
        $account = $this->account($target);

        return $this->canView($actor, $target) && null !== $account
            && [] === array_diff($account->getRoles(), ['ROLE_USER', 'ROLE_DEMO_REPORTS']);
    }

    private function account(UserRecord $target): ?DemoAccount
    {
        $number = filter_var($target->id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (false === $number || (string) $number !== $target->id) {
            return null;
        }

        return $this->manager->find(DemoAccount::class, $number);
    }
}
