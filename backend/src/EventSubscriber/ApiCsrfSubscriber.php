<?php

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class ApiCsrfSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly CsrfTokenManagerInterface $csrfTokenManager)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['validateCsrfToken', 8]];
    }

    public function validateCsrfToken(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (!str_starts_with($request->getPathInfo(), '/api/v1/')
            || !in_array($request->getMethod(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            || in_array($request->getPathInfo(), ['/api/v1/auth/register', '/api/v1/auth/csrf'], true)) {
            return;
        }

        $token = $request->headers->get('X-CSRF-Token', '');
        if (!$this->csrfTokenManager->isTokenValid(new CsrfToken('api', $token))) {
            $event->setResponse(new JsonResponse(['error' => 'Jeton de sécurité absent ou expiré.'], JsonResponse::HTTP_FORBIDDEN));
        }
    }
}
