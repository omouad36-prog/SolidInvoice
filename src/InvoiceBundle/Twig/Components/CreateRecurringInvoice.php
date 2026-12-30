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

namespace SolidInvoice\InvoiceBundle\Twig\Components;

use Brick\Math\Exception\MathException;
use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\CoreBundle\Billing\TotalCalculator;
use SolidInvoice\CoreBundle\Twig\Components\ReordersLines;
use SolidInvoice\InvoiceBundle\Entity\RecurringInvoice;
use SolidInvoice\InvoiceBundle\Enum\PaymentTerms;
use SolidInvoice\InvoiceBundle\Form\Type\RecurringInvoiceType;
use SolidInvoice\SettingsBundle\SystemConfig;
use SolidInvoice\TaxBundle\Calculator\Result\TaxSummaryRow;
use SolidInvoice\TaxBundle\Calculator\TaxCalculatorInterface;
use SolidInvoice\TaxBundle\Entity\Tax;
use SolidInvoice\TaxBundle\Repository\TaxRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\LiveComponent\LiveCollectionTrait;
use Symfony\UX\TwigComponent\Attribute\ExposeInTemplate;
use Symfony\UX\TwigComponent\Attribute\PostMount;

/**
 * @see \SolidInvoice\InvoiceBundle\Tests\Twig\Components\CreateRecurringInvoiceTest
 */
#[AsLiveComponent]
final class CreateRecurringInvoice extends AbstractController
{
    use DefaultActionTrait;
    use LiveCollectionTrait {
        submitFormOnRender as private baseSubmitFormOnRender;
    }
    use ReordersLines;

    /**
     * @var list<TaxSummaryRow>
     */
    private array $taxBreakdown = [];

    #[LiveProp(writable: true, fieldName: 'formData')]
    public RecurringInvoice $invoice;

    #[LiveProp(writable: true)]
    public bool $isEdit = false;

    #[LiveProp(writable: true)]
    public ?string $previousClientId = null;

    public function __construct(
        private readonly ClientRepository $clientRepository,
        private readonly TotalCalculator $totalCalculator,
        private readonly TaxRepository $taxRepository,
        private readonly SystemConfig $systemConfig,
        private readonly ?TaxCalculatorInterface $taxCalculator = null,
    ) {
    }

    #[PostMount]
    public function trackClient(): void
    {
        $this->previousClientId = $this->invoice->getClient()?->getId()?->toString();
        $this->preRender();
    }

    /**
     * Choosing a different client on a new schedule switches to that client's payment terms.
     * Priority 10 runs this before the form is submitted, so the new value is part of it.
     */
    #[PreReRender(priority: 10)]
    public function applyClientPaymentTerms(): void
    {
        $clientId = $this->formValues['client'] ?? null;

        if ($this->isEdit || $clientId === null || $clientId === '' || $clientId === $this->previousClientId) {
            return;
        }

        $this->previousClientId = $clientId;
        $this->formValues['paymentTerms'] = PaymentTerms::forClient($this->clientRepository->find($clientId), $this->systemConfig)->value;
    }

    /**
     * Submit the LiveComponent form and ALWAYS recalculate live totals afterward,
     * even when form validation fails (HTTP 422).
     *
     * @throws MathException
     */
    #[PreReRender]
    public function submitFormOnRender(): void
    {
        try {
            $this->baseSubmitFormOnRender();
        } finally {
            $this->preRender();
        }
    }

    /**
     * @throws MathException
     */
    public function preRender(): void
    {
        foreach ($this->invoice->getLines() as $line) {
            foreach ($line->getTaxes() as $lineTax) {
                $tax = $lineTax->getTax();
                if ($lineTax->getSnapshottedAt() === null && $tax instanceof Tax) {
                    $lineTax->snapshotFrom($tax);
                }
            }
            $line->updateTotal();
        }

        $this->totalCalculator->calculateTotals($this->invoice);

        if ($this->taxCalculator instanceof TaxCalculatorInterface) {
            $this->taxBreakdown = $this->taxCalculator->calculate($this->invoice)->summaryRows;
        } else {
            $this->taxBreakdown = [];
        }
    }

    /**
     * @return FormInterface<mixed>
     */
    protected function instantiateForm(): FormInterface
    {
        $options = [];

        if (($this->formValues['client'] ?? '') !== '') {
            $client = $this->clientRepository->find($this->formValues['client']);
            $options['currency'] = $client?->getCurrency();
        }

        return $this->createForm(RecurringInvoiceType::class, $this->invoice, $options);
    }

    #[LiveAction]
    public function clearClient(): void
    {
        $this->formValues['client'] = '';
    }

    #[ExposeInTemplate]
    public function hasTax(): bool
    {
        return $this->taxRepository->taxRatesConfigured();
    }

    /**
     * @return list<TaxSummaryRow>
     */
    #[ExposeInTemplate]
    public function getTaxBreakdown(): array
    {
        return $this->taxBreakdown;
    }
}
