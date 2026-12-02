<?php

namespace App\Security;

use App\Entity\User;
use App\Service\EmailNotificationService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;
use Symfony\Component\Uid\Uuid;

final class JsonLoginSuccessHandler implements AuthenticationSuccessHandlerInterface
{
    public function __construct(private readonly EmailNotificationService $emailNotifications)
    {
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token): JsonResponse
    {
        $user = $token->getUser();
        if ($user instanceof User) {
            $this->emailNotifications->notify(
                $user->getId(),
                'login:'.Uuid::v7()->toRfc4122(),
                'Nouvelle connexion à votre espace samakalpè',
                'Une connexion à votre espace samakalpè vient d’avoir lieu. Si vous n’en êtes pas à l’origine, contactez le support.',
            );
        }

        return new JsonResponse([
            'user' => [
                'id' => $user->getId(),
                'email' => $user->getEmail(),
                'firstName' => $user->getFirstName(),
                'lastName' => $user->getLastName(),
                'currency' => $user->getCurrency(),
                'locale' => $user->getLocale(),
            ],
        ]);
    }
}
