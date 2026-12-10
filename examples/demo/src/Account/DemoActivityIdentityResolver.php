<?php

declare(strict_types=1);

namespace Novora\Demo\Account;

use Doctrine\ORM\EntityManagerInterface;
use Novora\Demo\Entity\DemoAccount;
use Novora\UserCenterBundle\Activity\ActivityIdentityResolverInterface;
use Novora\UserCenterBundle\Session\SessionIdentityResolverInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

/** Example for a host with one Doctrine user provider and opaque numeric IDs. */
final readonly class DemoActivityIdentityResolver implements ActivityIdentityResolverInterface, SessionIdentityResolverInterface
{
    public function __construct(private EntityManagerInterface $manager)
    {
    }

    public function resolve(UserInterface $user): ?string
    {
        return $user instanceof DemoAccount ? (string) $user->getId() : null;
    }

    public function resolveFailedLogin(LoginFailureEvent $event): ?string
    {
        $badge = $event->getPassport()?->getBadge(UserBadge::class);
        if (!$badge instanceof UserBadge) {
            return null;
        }
        $account = $this->manager->getRepository(DemoAccount::class)->findOneBy(['email' => $badge->getUserIdentifier()]);

        return $account instanceof DemoAccount ? $this->resolve($account) : null;
    }
}
