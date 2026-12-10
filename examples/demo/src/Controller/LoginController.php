<?php

declare(strict_types=1);

namespace Novora\Demo\Controller;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Twig\Environment;

final readonly class LoginController
{
    public function __construct(private Environment $twig)
    {
    }

    #[Route('/', name: 'demo_home', methods: ['GET'])]
    public function home(): Response
    {
        return new RedirectResponse('/admin/users');
    }

    #[Route('/login', name: 'demo_login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $authentication): Response
    {
        $response = new Response($this->twig->render('login.html.twig', [
            'last_username' => $authentication->getLastUsername(),
            'login_failed' => null !== $authentication->getLastAuthenticationError(),
        ]));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    #[Route('/account', name: 'demo_account', methods: ['GET'])]
    public function account(): Response
    {
        $response = new Response($this->twig->render('account.html.twig'));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    #[Route('/logout', name: 'demo_logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('The security firewall handles logout.');
    }
}
