<?php

declare(strict_types=1);

namespace SolidInvoice\UserBundle\Listener;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

final readonly class SlimSignupRestrictions implements EventSubscriberInterface
{
    public function __construct(#[Autowire('%env(bool:SOLIDINVOICE_PUBLIC_SIGNUP_V1)%')] private bool $enabled)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 19]];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (! $this->enabled || ! $event->isMainRequest()) {
            return;
        }

        $path = $event->getRequest()->getPathInfo();
        if ($path === '/users' || str_starts_with($path, '/users/') || str_starts_with($path, '/invite/accept/') || str_starts_with($path, '/oauth/connect/') || str_starts_with($path, '/oauth/check/')
            || ($path === '/register' && $event->getRequest()->query->has('invitation'))) {
            throw new NotFoundHttpException();
        }
    }
}
