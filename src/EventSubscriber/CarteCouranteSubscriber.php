<?php

namespace App\EventSubscriber;

use App\Service\CarteCourante;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/** Mémorise (cookie) la carte consultée, pour y revenir à la prochaine connexion. */
class CarteCouranteSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => 'onResponse'];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $response = $event->getResponse();
        $carteId = (int) ($request->attributes->get('_route_params')['carteId'] ?? 0);

        if ($carteId <= 0 || !$response->isSuccessful() || $request->cookies->get(CarteCourante::COOKIE) === (string) $carteId) {
            return;
        }

        $response->headers->setCookie(
            Cookie::create(CarteCourante::COOKIE, (string) $carteId)
                ->withExpires(new \DateTimeImmutable('+1 year'))
                ->withPath('/')
                ->withSecure($request->isSecure())
                ->withHttpOnly(true)
                ->withSameSite(Cookie::SAMESITE_LAX)
        );
    }
}
