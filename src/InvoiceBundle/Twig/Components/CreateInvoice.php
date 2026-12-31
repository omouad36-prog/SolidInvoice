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
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\CoreBundle\Billing\TotalCalculator;
use SolidInvoice\CoreBundle\Locale\ManualEmailLocale;
use SolidInvoice\CoreBundle\Entity\Discount;
use SolidInvoice\CoreBundle\Entity\Product;
use SolidInvoice\CoreBundle\Enum\CustomFieldTarget;
use SolidInvoice\CoreBundle\Repository\ProductRepository;
use SolidInvoice\CoreBundle\Service\CustomField\CustomFieldFormWriter;
use SolidInvoice\CoreBundle\Twig\Components\ReordersLines;
use SolidInvoice\InvoiceBundle\DTO\InvoiceFormDTO;
use SolidInvoice\InvoiceBundle\Email\InvoiceEmail;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceClientMode;
use SolidInvoice\InvoiceBundle\Enum\PaymentTerms;
use SolidInvoice\InvoiceBundle\Form\Type\InvoiceType;
use SolidInvoice\InvoiceBundle\Manager\InvoiceFormManager;
use SolidInvoice\InvoiceBundle\Model\Graph;
use SolidInvoice\MoneyBundle\Calculator;
use SolidInvoice\MoneyBundle\Form\Extension\MoneyExtension;
use SolidInvoice\SaasBundle\Feature\Feature;
use SolidInvoice\SettingsBundle\SystemConfig;
use SolidInvoice\TaxBundle\Calculator\Result\TaxSummaryRow;
use SolidInvoice\TaxBundle\Calculator\TaxCalculatorInterface;
use SolidInvoice\TaxBundle\Repository\TaxRepository;
use SolidWorx\Platform\PlatformBundle\Feature\FeatureGate;
use SolidWorx\Platform\PlatformBundle\Security\EmailVerification\EmailVerificationGateInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\LiveComponent\LiveCollectionTrait;
use Symfony\UX\TwigComponent\Attribute\ExposeInTemplate;
use Symfony\UX\TwigComponent\Attribute\PostMount;

/**
 * @see \SolidInvoice\InvoiceBundle\Tests\Twig\Components\CreateInvoiceTest
 */
#[AsLiveComponent]
final class CreateInvoice extends AbstractController
{
    use DefaultActionTrait;
    use LiveCollectionTrait {
        submitFormOnRender as private baseSubmitFormOnRender;
    }
    use ReordersLines;

    public InvoiceFormDTO $dto;

    /**
     * @var list<TaxSummaryRow>
     */
    private array $taxBreakdown = [];

    #[LiveProp(writable: false)]
    public bool $isEdit = false;

    #[LiveProp(writable: false, fieldName: 'invoiceEntity')]
    public ?Invoice $invoice = null;

    // Signed by LiveComponent: preserve the original suggestion across AJAX renders.
    #[LiveProp(writable: false)]
    public ?string $initialBillingId = null;

    #[LiveProp(writable: true)]
    public ?string $previousClientId = null;

    #[LiveProp(writable: true)]
    public ?string $selectedProductId = null;

    public function __construct(
        private readonly ClientRepository $clientRepository,
        private readonly TotalCalculator $totalCalculator,
        private readonly TaxRepository $taxRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly WorkflowInterface $invoiceStateMachine,
        private readonly MailerInterface $mailer,
        private readonly RouterInterface $router,
        private readonly InvoiceFormManager $formManager,
        private readonly Calculator $calculator,
        private readonly EmailVerificationGateInterface $emailVerificationGate,
        private readonly CustomFieldFormWriter $customFieldFormWriter,
        private readonly FeatureGate $featureGate,
        private readonly SystemConfig $systemConfig,
        private readonly ?ProductRepository $productRepository = null,
        private readonly ?TaxCalculatorInterface $taxCalculator = null,
        private readonly ?ManualEmailLocale $manualEmailLocale = null,
    ) {
        $this->dto = new InvoiceFormDTO();
    }

    /**
     * Auto-select contacts on initial mount when a client is pre-selected.
     * Priority 10 ensures this runs BEFORE initializeForm() (priority 0) so
     * the DTO has contacts set before the form is created.
     */
    #[PostMount(priority: 10)]
    public function initializeContacts(): void
    {
        $client = $this->dto->client;

        if (! $client instanceof Client) {
            return;
        }

        // Track an existing selection so the first render cannot overwrite a
        // recipient the operator deliberately unchecked.
        $this->previousClientId = (string) $client->getId();
        if ($this->dto->users->isEmpty()) {
            foreach ($client->getContacts() as $contact) {
                if ($contact->getCompanyId() === $client->getCompanyId()) {
                    $this->dto->users->add($contact);
                }
            }
        }
    }

    /**
     * Compute initial line and invoice totals on mount (e.g. when editing or pre-populated).
     *
     * @throws MathException
     */
    #[PostMount(priority: -10)]
    public function initializeTotals(): void
    {
        $this->calculateTotals();
    }

    #[PostMount(priority: -20)]
    public function rememberInitialBillingId(): void
    {
        if (! $this->isEdit) {
            $this->initialBillingId = (string) $this->getForm()->get('invoiceId')->getViewData();
        }
    }

    /**
     * Auto-select contacts when client changes during re-render.
     * Priority 10 ensures this runs BEFORE submitFormOnRender() (priority 0)
     * so the contacts are included in the form submission.
     */
    #[PreReRender(priority: 10)]
    public function autoSelectContactsOnClientChange(): void
    {
        $this->maybeAutoSelectContacts();
        $this->applyPaymentTerms();
    }

    /**
     * Submit the LiveComponent form and ALWAYS recalculate live totals afterward,
     * even when form validation fails (HTTP 422, e.g. before a customer is selected).
     *
     * @throws MathException
     */
    #[PreReRender]
    public function submitFormOnRender(): void
    {
        try {
            $this->baseSubmitFormOnRender();
        } finally {
            $this->calculateTotals();
        }
    }

    /**
     * Calculate line and invoice preview totals from the current DTO.
     *
     * @throws MathException
     */
    public function calculateTotals(): void
    {
        /** @var InvoiceFormDTO $dto */
        $dto = $this->getForm()->getData();
        $this->dto = $dto;
        // Skip calculation if data is incomplete
        if (! $this->canCalculateTotals()) {
            $this->dto->total = '0';
            $this->dto->baseTotal = '0';
            $this->dto->tax = '0';
            $this->taxBreakdown = [];
            return;
        }

        // Create temporary invoice from DTO to calculate totals even before a client is selected
        $tempInvoice = $this->formManager->createInvoiceFromDTO($this->dto, true);
        $this->totalCalculator->calculateTotals($tempInvoice);

        if ($this->taxCalculator instanceof TaxCalculatorInterface) {
            $this->taxBreakdown = $this->taxCalculator->calculate($tempInvoice)->summaryRows;
        } else {
            $this->taxBreakdown = [];
        }

        // Copy calculated totals back to DTO (convert BigNumber to string)
        $this->dto->total = (string) $tempInvoice->getTotal();
        $this->dto->baseTotal = (string) $tempInvoice->getBaseTotal();
        $this->dto->tax = (string) $tempInvoice->getTax();
    }

    /**
     * @return FormInterface<mixed>
     */
    protected function instantiateForm(): FormInterface
    {
        $options = [];

        // Set currency based on client (existing or from DTO) or use system default
        if ($this->dto->client instanceof Client) {
            $options['currency'] = $this->dto->client->getCurrency();
        } elseif (($this->formValues['client'] ?? '') !== '') {
            $client = $this->clientRepository->find($this->formValues['client']);
            $options['currency'] = $client?->getCurrency();
        }

        if ($this->isEdit && $this->invoice instanceof Invoice && $this->invoice->getId() instanceof Ulid) {
            $options['existing_target_id'] = $this->invoice->getId();
        }

        return $this->createForm(InvoiceType::class, $this->dto, $options);
    }

    #[LiveAction]
    public function clearClient(): void
    {
        $this->formValues['client'] = '';
        $this->formValues['users'] = [];
        $this->previousClientId = null;
    }

    #[LiveAction]
    public function saveDraft(): ?Response
    {
        return $this->saveInvoice('draft');
    }

    #[LiveAction]
    public function saveUpdate(): ?Response
    {
        return $this->saveInvoice('save');
    }

    #[LiveAction]
    public function savePublish(): ?Response
    {
        return $this->saveInvoice('publish');
    }

    #[LiveAction]
    public function saveSend(#[LiveArg] ?string $emailLocale = null): ?Response
    {
        if ($this->emailVerificationGate->isGated()) {
            $this->addFlash('error', 'email_verification.flash.send_invoice');
            return null;
        }

        if (! ManualEmailLocale::valid($emailLocale)) {
            $this->addFlash('error', 'invoice.payment_request.error.invalid_locale');
            return null;
        }

        $operation = fn (): ?Response => $this->saveInvoice('send');
        return $this->manualEmailLocale !== null ? $this->manualEmailLocale->run($emailLocale, $operation) : $operation();
    }

    private function saveInvoice(string $action): ?Response
    {
        if ($this->isEdit && $this->invoice instanceof Invoice
            && ! $this->invoice->hasCanadianSaleDiscountPolicy()
            && $this->invoice->getCurrency()->getCode() === 'CAD'
            && ! in_array($this->invoice->getStatusValue(), ['new', 'draft'], true)) {
            $this->addFlash('warning', 'invoice.edit.historical');
            return $this->redirect($this->router->generate('_invoices_view', ['id' => $this->invoice->getId()]));
        }

        $this->submitForm();

        $form = $this->getForm();

        if (! $form->isValid()) {
            // Totals already recalculated by PreReRender hook
            return null;
        }

        /** @var InvoiceFormDTO $dto */
        $dto = $form->getData();

        // Convert DTO to Invoice entity
        // If clientMode=New, manager creates unpersisted client
        // Client will be persisted via cascade when invoice is saved
        if ($this->isEdit) {
            assert($this->invoice instanceof Invoice);

            $this->formManager->updateInvoiceFromDTO($this->invoice, $dto);
            $this->totalCalculator->calculateTotals($this->invoice);

            if (('send' === $action || 'publish' === $action) && $this->invoiceStateMachine->can($this->invoice, Graph::TRANSITION_ACCEPT)) {
                $this->invoiceStateMachine->apply($this->invoice, Graph::TRANSITION_ACCEPT);
            }

            $invoiceId = $this->invoice->getId();
            if ($invoiceId instanceof Ulid && $this->featureGate->isEnabled(Feature::CustomFields->value) && $form->has('customFields')) {
                $this->customFieldFormWriter->write(
                    $form->get('customFields'),
                    CustomFieldTarget::INVOICE,
                    $invoiceId,
                    $this->invoice,
                );
            }

            $this->entityManager->flush();

            if ('send' === $action) {
                if ($this->invoice->getUsers()->isEmpty()) {
                    $this->addFlash('error', 'invoice.send.no_recipients');
                } else {
                    $email = new InvoiceEmail($this->invoice);
                    if (($locale = $this->manualEmailLocale?->selected()) !== null) {
                        $email->locale($locale);
                    }
                    $this->mailer->send($email);
                }
            }

            $this->addFlash('success', 'invoice.edit.success');

            $url = $this->router->generate('_invoices_view', ['id' => $this->invoice->getId()]);
            return $this->redirect($url);
        }

        $invoice = $this->formManager->createInvoiceFromDTO($dto);
        $invoice->setAutomaticBillingNumber($this->initialBillingId !== null && $dto->invoiceId === $this->initialBillingId);
        $this->totalCalculator->calculateTotals($invoice);

        // Apply state transitions
        if (! $invoice->getId() instanceof Ulid) {
            $this->invoiceStateMachine->apply($invoice, Graph::TRANSITION_NEW);
        }

        // Publish the invoice if the action is 'send' or 'publish'
        if ('send' === $action || 'publish' === $action) {
            $this->invoiceStateMachine->apply($invoice, Graph::TRANSITION_ACCEPT);
        }

        // Persist invoice (client cascades if new)
        $this->entityManager->persist($invoice);
        $this->entityManager->flush();

        $newInvoiceId = $invoice->getId();
        if ($newInvoiceId instanceof Ulid && $this->featureGate->isEnabled(Feature::CustomFields->value) && $form->has('customFields')) {
            $this->customFieldFormWriter->write(
                $form->get('customFields'),
                CustomFieldTarget::INVOICE,
                $newInvoiceId,
                $invoice,
            );
            $this->entityManager->flush();
        }

        // Send the invoice only if the action is 'send'
        if ('send' === $action) {
            if ($invoice->getUsers()->isEmpty()) {
                $this->addFlash('error', 'invoice.send.no_recipients');
            } else {
                $email = new InvoiceEmail($invoice);
                    if (($locale = $this->manualEmailLocale?->selected()) !== null) {
                        $email->locale($locale);
                    }
                    $this->mailer->send($email);
            }
        }

        // Add flash message and redirect
        $this->addFlash('success', 'invoice.create.success');

        $url = $this->router->generate('_invoices_view', ['id' => $invoice->getId()]);
        return $this->redirect($url);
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

    #[ExposeInTemplate]
    public function hasTermsOrNotes(): bool
    {
        return ($this->dto->terms !== null && $this->dto->terms !== '')
            || ($this->dto->notes !== null && $this->dto->notes !== '');
    }

    #[ExposeInTemplate]
    public function hasClients(): bool
    {
        return $this->clientRepository->getTotalClients() > 0;
    }

    /**
     * Calculate discount amount from DTO for template display
     */
    #[ExposeInTemplate]
    public function getDiscountAmount(): string
    {
        if (! $this->dto->discount instanceof Discount) {
            return '0';
        }

        // Skip calculation if we can't create an invoice (incomplete data)
        if (! $this->canCalculateTotals()) {
            return '0';
        }

        // Create temporary invoice to leverage Calculator
        try {
            $tempInvoice = $this->formManager->createInvoiceFromDTO($this->dto, true);
            $this->totalCalculator->calculateTotals($tempInvoice);

            return (string) $this->calculator->calculateDiscount($tempInvoice);
        } catch (InvalidArgumentException) {
            // Client data incomplete during mode switching
            return '0';
        }
    }

    /**
     * Check if we have enough data to calculate totals
     */
    private function canCalculateTotals(): bool
    {
        return ! $this->dto->lines->isEmpty();
    }

    /**
     * Auto-select all contacts when client changes during re-render.
     */
    private function maybeAutoSelectContacts(): void
    {
        $currentClientId = $this->formValues['client'] ?? null;

        // Skip if no client selected
        if ($currentClientId === null || $currentClientId === '') {
            return;
        }

        // Skip if client hasn't changed (already processed)
        if ($this->previousClientId === $currentClientId) {
            return;
        }

        // Update tracking and auto-select contacts
        $this->previousClientId = $currentClientId;
        $this->autoSelectContacts($currentClientId);

        if (! $this->isEdit) {
            $this->formValues['paymentTerms'] = PaymentTerms::forClient($this->clientRepository->find($currentClientId), $this->systemConfig)->value;
        }
    }

    /**
     * Fill in the due date from the payment terms, so the user sees it before saving.
     * The entity applies the same rule again when the invoice is saved.
     */
    private function applyPaymentTerms(): void
    {
        $terms = PaymentTerms::tryFrom((string) ($this->formValues['paymentTerms'] ?? ''));
        $invoiceDate = (string) ($this->formValues['invoiceDate'] ?? '');

        if (! $terms instanceof PaymentTerms || $terms === PaymentTerms::Custom || $invoiceDate === '') {
            return;
        }

        try {
            $this->formValues['due'] = $terms->dueDate(CarbonImmutable::parse($invoiceDate))?->format('Y-m-d');
        } catch (InvalidFormatException) {
            // A half-typed date; the next render tries again.
        }
    }

    /**
     * Auto-select all contacts for the given client.
     */
    private function autoSelectContacts(string $clientId): void
    {
        $client = $this->clientRepository->find($clientId);
        if (! $client instanceof Client) {
            return;
        }

        // Auto-select all contacts
        $contactIds = [];
        foreach ($client->getContacts() as $contact) {
            $contactIds[] = (string) $contact->getId();
        }

        $this->formValues['users'] = $contactIds;
    }

    /**
     * @return list<Product>
     */
    #[ExposeInTemplate]
    public function availableProducts(): array
    {
        return $this->productRepository?->findActiveOrdered() ?? [];
    }

    #[LiveAction]
    public function addSelectedProduct(): void
    {
        if ($this->productRepository === null || $this->selectedProductId === null || $this->selectedProductId === '') {
            return;
        }

        if (! Ulid::isValid($this->selectedProductId)) {
            return;
        }

        $product = $this->productRepository->find(Ulid::fromString($this->selectedProductId));
        if (! $product instanceof Product) {
            return;
        }

        $taxes = [];
        $isTaxExempt = (string) $this->systemConfig->get('system/tax/exempt') === '1';
        if (! $isTaxExempt) {
            foreach ($product->getConfiguredTaxes() as $tax) {
                $taxes[] = ['tax' => (string) $tax->getId()];
            }
        }

        $decimalPrice = $product->getPrice()->toBigDecimal()->dividedBy(100, 2, RoundingMode::HalfUp)->__toString();
        $newLine = [
            'name' => $product->getDisplayLabel(),
            'description' => $product->getDescription() ?? '',
            'price' => MoneyExtension::normalizeSubmittedAmount($decimalPrice),
            'qty' => '1',
            'taxes' => $taxes,
        ];

        $lines = $this->formValues['lines'] ?? [];
        $firstPriceNormalized = str_replace(',', '.', MoneyExtension::normalizeSubmittedAmount((string) ($lines[0]['price'] ?? '0')));
        if (
            count($lines) === 1
            && trim((string) ($lines[0]['name'] ?? '')) === ''
            && trim((string) ($lines[0]['description'] ?? '')) === ''
            && ((float) $firstPriceNormalized) === 0.0
        ) {
            $lines[0] = $newLine;
        } else {
            $lines[] = $newLine;
        }

        $this->formValues['lines'] = $lines;
        $this->selectedProductId = null;
    }
}
