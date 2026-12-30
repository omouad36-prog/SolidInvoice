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

namespace SolidInvoice\InvoiceBundle\Message\Handler;

use Brick\Math\Exception\MathException;
use JsonException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\InvoiceBundle\Exception\InvalidTransitionException;
use SolidInvoice\InvoiceBundle\Manager\InvoiceManager;
use SolidInvoice\InvoiceBundle\Message\CreateInvoiceFromRecurring;
use SolidInvoice\InvoiceBundle\Model\Graph;
use SolidInvoice\InvoiceBundle\Repository\RecurringInvoiceRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * @see \SolidInvoice\InvoiceBundle\Tests\Message\Handler\CreateInvoiceFromRecurringHandlerTest
 */
#[AsMessageHandler(fromTransport: 'sync')]
final readonly class CreateInvoiceFromRecurringHandler
{
    public function __construct(
        private InvoiceManager $invoiceManager,
        private WorkflowInterface $invoiceStateMachine,
        private CompanySelector $companySelector,
        private LoggerInterface $logger,
        private ClockInterface $clock,
        private RecurringInvoiceRepository $recurringInvoiceRepository,
        #[Autowire('%env(SOLIDINVOICE_COMMERCIAL_ACCESS_ENFORCEMENT)%')]
        private string $commercialAccessEnforcement = '1',
    ) {
    }

    public function __invoke(CreateInvoiceFromRecurring $message): void
    {
        $invoice = $this->recurringInvoiceRepository->find($message->getRecurringInvoiceId());
        if (null === $invoice) {
            $this->logger->error('Recurring invoice not found', ['recurring_invoice_id' => $message->getRecurringInvoiceId()]);

            return;
        }

        $company = $invoice->getCompany();
        $now = $this->clock->now();
        // Re-check at execution, even if an earlier scheduler dispatch was permitted.
        if (! $company->allowsCommercialOperations($this->commercialAccessEnforcement, $now)) {
            return;
        }

        $this->companySelector->switchCompany($company->getId());

        try {
            if ($invoice->hasInvoiceForDay($now)) {
                return;
            }

            $newInvoice = $this->invoiceManager->createFromRecurring($invoice);
            $this->invoiceManager->create($newInvoice);
            $this->invoiceStateMachine->apply($newInvoice, Graph::TRANSITION_ACCEPT);
        } catch (MathException | InvalidTransitionException | JsonException $e) {
            $this->logger->error('An error occurred while creating invoice from recurring', ['exception' => $e]);
        } finally {
            $this->companySelector->reset();
        }
    }
}
