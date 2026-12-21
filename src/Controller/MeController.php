<?php

namespace App\Controller;

use App\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Le compte connecté, tel que le serveur le voit : les rôles sont ceux du jeton de sécurité, ceux-là mêmes que
 * les contrôles d'accès consultent. L'authentificateur JWT les relit en base à chaque requête, pas dans le JWT.
 */
final class MeController extends AbstractController
{
    #[Route('/api/me', name: 'api_me', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function __invoke(#[CurrentUser] User $user, Security $security): JsonResponse
    {
        return $this->json(['email' => $user->getEmail(), 'roles' => $security->getToken()?->getRoleNames() ?? []]);
    }
}
