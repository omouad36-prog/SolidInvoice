<?php

declare(strict_types=1);

/*
 * This file is part of SolidInvoice project.
 *
 * (c) Pierre du Plessis <open-source@solidworx.co>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace SolidInvoice\CoreBundle\Listener;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/** Keeps unused developer/integration entry points unavailable in the customer edition. */
final readonly class CustomerEditionListener implements EventSubscriberInterface
{
    public function __construct(
        #[Autowire('%env(bool:SOLIDINVOICE_ENABLE_DEVELOPER_FEATURES)%')]
        private bool $developerFeaturesEnabled = true,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Block before the router and the token/OAuth firewalls can process these requests.
        return [KernelEvents::REQUEST => ['onKernelRequest', 64]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (! $event->isMainRequest() || $this->developerFeaturesEnabled) {
            return;
        }

        $path = rawurldecode($event->getRequest()->getPathInfo());
        if (preg_match('~^/(?:api|_mcp|mcp|profile/(?:api|connected-apps)|notifications/integrations|oauth/(?:authorize|token|register|revoke)|\\.well-known/(?:api-catalog|oauth-authorization-server|oauth-protected-resource|mcp|agent-skills)|_(?:profiler|wdt)|install|_components/(?:CreateApiToken|ApiToken[^/]*|NotificationIntegrations|NotificationMarketplace|NotificationTransportConfiguration|SystemInstallation))(?:[/.]|$)~i', $path) === 1) {
            $event->setResponse(new Response('Not Found', Response::HTTP_NOT_FOUND));
        }
    }
}
