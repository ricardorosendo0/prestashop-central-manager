<?php

namespace App\Controller;

use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class SessionController extends AbstractController
{
    #[Route('/api/session', methods: ['GET'])]
    public function session(CsrfTokenManagerInterface $tokens): JsonResponse
    {
        $user = $this->getUser();

        return $this->json([
            'user' => $user instanceof User ? [
                'email' => $user->email,
                'admin' => $user->admin,
                'tenant' => $user->tenant->name,
            ] : null,
            'csrf' => $tokens->getToken($user ? 'api' : 'login')->getValue(),
            'logoutCsrf' => $user ? $tokens->getToken('logout')->getValue() : null,
        ], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/login', name: 'app_login', methods: ['POST'])]
    public function login(): never
    {
        throw new \LogicException('Handled by the security firewall.');
    }

    #[Route('/api/logout', name: 'app_logout', methods: ['POST'])]
    public function logout(): Response
    {
        throw new \LogicException('Handled by the security firewall.');
    }
}
