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

namespace SolidInvoice\ApiBundle\Event\Listener;

use ApiPlatform\Symfony\EventListener\EventPriorities;
use SolidInvoice\CoreBundle\Generator\BillingIdGenerator;
use SolidInvoice\QuoteBundle\Entity\Quote;
use SolidInvoice\QuoteBundle\Enum\QuoteStatus;
use SolidInvoice\QuoteBundle\Model\Graph;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ViewEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * @see \SolidInvoice\ApiBundle\Tests\Event\Listener\QuoteCreateListenerTest
 */
class QuoteCreateListener implements EventSubscriberInterface
{
    public function __construct(
        private readonly WorkflowInterface $quoteStateMachine,
        private readonly ?BillingIdGenerator $billingIdGenerator = null,
    ) {
    }

    /**
     * @return array<string, list<list<string|int>>>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::VIEW => [['setQuoteStatus', EventPriorities::PRE_WRITE]],
        ];
    }

    public function setQuoteStatus(ViewEvent $event): void
    {
        $quote = $event->getControllerResult();
        $method = $event->getRequest()->getMethod();

        if (! $quote instanceof Quote || Request::METHOD_POST !== $method || ! $event->isMainRequest() || $quote->getStatus() instanceof QuoteStatus) {
            return;
        }

        if ($quote->getQuoteId() === '' && $this->billingIdGenerator instanceof BillingIdGenerator) {
            $quote->setQuoteId($this->billingIdGenerator->generate($quote, ['field' => 'quoteId']));
        }

        $this->quoteStateMachine->apply($quote, Graph::TRANSITION_NEW);
    }
}
