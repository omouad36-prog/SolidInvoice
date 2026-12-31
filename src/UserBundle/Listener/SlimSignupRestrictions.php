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

        $request = $event->getRequest();
        $path = $request->getPathInfo();
        // The slim edition has no verified email-change workflow. Reject any
        // attempted profile form email mutation, including crafted requests.
        if ($request->isMethod('POST') && $path === '/profile/edit') {
            $fields = $request->request->all();
            $containsEmail = static function (array $values) use (&$containsEmail): bool {
                foreach ($values as $key => $value) {
                    if (strtolower((string) $key) === 'email' || (is_array($value) && $containsEmail($value))) {
                        return true;
                    }
                }
                return false;
            };
            if ($containsEmail($fields)) {
                throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException('Email changes are not available.');
            }
        }
        if ($path === '/users' || str_starts_with($path, '/users/') || str_starts_with($path, '/invite/accept/') || str_starts_with($path, '/oauth/connect/') || str_starts_with($path, '/oauth/check/')
            || ($path === '/register' && $event->getRequest()->query->has('invitation'))) {
            throw new NotFoundHttpException();
        }
    }
}
