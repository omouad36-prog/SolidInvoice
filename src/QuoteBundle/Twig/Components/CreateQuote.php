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

namespace SolidInvoice\QuoteBundle\Twig\Components;

use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Repository\ClientRepository;
use SolidInvoice\CoreBundle\Billing\TotalCalculator;
use SolidInvoice\CoreBundle\Locale\ManualEmailLocale;
use SolidInvoice\CoreBundle\Company\CompanySelectorInterface;
use SolidInvoice\CoreBundle\Entity\Discount;
use SolidInvoice\CoreBundle\Entity\Product;
use SolidInvoice\CoreBundle\Enum\CustomFieldTarget;
use SolidInvoice\CoreBundle\Repository\ProductRepository;
use SolidInvoice\CoreBundle\Service\CustomField\CustomFieldFormWriter;
use SolidInvoice\CoreBundle\Twig\Components\ReordersLines;
use SolidInvoice\MoneyBundle\Calculator;
use SolidInvoice\MoneyBundle\Form\Extension\MoneyExtension;
use SolidInvoice\QuoteBundle\DTO\QuoteFormDTO;
use SolidInvoice\QuoteBundle\Entity\Quote;
use SolidInvoice\QuoteBundle\Enum\QuoteClientMode;
use SolidInvoice\QuoteBundle\Form\Type\QuoteType;
use SolidInvoice\QuoteBundle\Mailer\QuoteMailer;
use SolidInvoice\QuoteBundle\Manager\QuoteFormManager;
use SolidInvoice\QuoteBundle\Model\Graph;
use SolidInvoice\SaasBundle\Feature\Feature;
use SolidInvoice\SettingsBundle\SystemConfig;
use SolidInvoice\TaxBundle\Calculator\Result\TaxSummaryRow;
use SolidInvoice\TaxBundle\Calculator\TaxCalculatorInterface;
use SolidInvoice\TaxBundle\Repository\TaxRepository;
use SolidWorx\Platform\PlatformBundle\Feature\FeatureGate;
use SolidWorx\Platform\PlatformBundle\Security\EmailVerification\EmailVerificationGateInterface;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Response;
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
 * @see \SolidInvoice\QuoteBundle\Tests\Twig\Components\CreateQuoteTest
 */
#[AsLiveComponent()]
final class CreateQuote extends AbstractController
{
    use DefaultActionTrait;
    use LiveCollectionTrait {
        submitFormOnRender as private baseSubmitFormOnRender;
    }
    use ReordersLines;

    public QuoteFormDTO $dto;

    /**
     * @var list<TaxSummaryRow>
     */
    private array $taxBreakdown = [];

    #[LiveProp(writable: false)]
    public bool $isEdit = false;

    #[LiveProp(writable: false, fieldName: 'quoteEntity')]
    public ?Quote $quote = null;

    // Signed by LiveComponent: preserve the original suggestion across AJAX renders.
    #[LiveProp(writable: false)]
    public ?string $initialBillingId = null;

    #[LiveProp(writable: false)]
    public ?string $previousClientId = null;

    #[LiveProp(writable: true)]
    public ?string $selectedProductId = null;

    public function __construct(
        private readonly ClientRepository $clientRepository,
        private readonly TotalCalculator $totalCalculator,
        private readonly TaxRepository $taxRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly WorkflowInterface $quoteStateMachine,
        private readonly RouterInterface $router,
        private readonly QuoteFormManager $formManager,
        private readonly Calculator $calculator,
        private readonly EmailVerificationGateInterface $emailVerificationGate,
        private readonly CustomFieldFormWriter $customFieldFormWriter,
        private readonly FeatureGate $featureGate,
        private readonly QuoteMailer $quoteMailer,
        private readonly CompanySelectorInterface $companySelector,
        private readonly ?ProductRepository $productRepository = null,
        private readonly ?SystemConfig $systemConfig = null,
        private readonly ?TaxCalculatorInterface $taxCalculator = null,
        private readonly ?ManualEmailLocale $manualEmailLocale = null,
    ) {
        $this->dto = new QuoteFormDTO();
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

        $companyId = $this->companySelector->getCompany();
        if (! $companyId instanceof Ulid || ! $client instanceof Client || $client->getCompanyId() !== $companyId->toBase58()) {
            return;
        }

        // Track a preselected client even when editing a draft with existing recipients,
        // so later renders do not overwrite the user's explicit recipient selection.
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
     * Compute initial line and quote totals on mount.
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
            $this->initialBillingId = (string) $this->getForm()->get('quoteId')->getViewData();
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
     * Calculate line and quote preview totals from the current DTO.
     *
     * @throws MathException
     */
    public function calculateTotals(): void
    {
        /** @var QuoteFormDTO $dto */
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

        // Create temporary quote from DTO to calculate totals even before a client is selected
        $tempQuote = $this->formManager->createQuoteFromDTO($this->dto, true);
        $this->totalCalculator->calculateTotals($tempQuote);

        if ($this->taxCalculator instanceof TaxCalculatorInterface) {
            $this->taxBreakdown = $this->taxCalculator->calculate($tempQuote)->summaryRows;
        } else {
            $this->taxBreakdown = [];
        }

        // Copy calculated totals back to DTO (convert BigNumber to string)
        $this->dto->total = (string) $tempQuote->getTotal();
        $this->dto->baseTotal = (string) $tempQuote->getBaseTotal();
        $this->dto->tax = (string) $tempQuote->getTax();
    }

    /**
     * @return FormInterface<mixed>
     */
    protected function instantiateForm(): FormInterface
    {
        $options = [];

        // Prefer the currently selected, company-scoped client over stale DTO data.
        $companyId = $this->companySelector->getCompany();
        $client = isset($this->formValues['client'])
            ? $this->findCompanyClient($this->formValues['client'])
            : $this->dto->client;
        if ($companyId instanceof Ulid && $client instanceof Client && $client->getCompanyId() === $companyId->toBase58()) {
            $options['currency'] = $client->getCurrency();
        }

        if ($this->isEdit && $this->quote instanceof Quote && $this->quote->getId() instanceof Ulid) {
            $options['existing_target_id'] = $this->quote->getId();
        }

        return $this->createForm(QuoteType::class, $this->dto, $options);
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
        return $this->saveQuote('draft');
    }

    #[LiveAction]
    public function saveUpdate(): ?Response
    {
        return $this->saveQuote('save');
    }

    #[LiveAction]
    public function savePublish(): ?Response
    {
        return $this->saveQuote('publish');
    }

    #[LiveAction]
    public function saveSend(#[LiveArg] ?string $emailLocale = null): ?Response
    {
        if ($this->emailVerificationGate->isGated()) {
            $this->addFlash('error', 'email_verification.flash.send_quote');
            return null;
        }

        if (! ManualEmailLocale::valid($emailLocale)) {
            $this->addFlash('error', 'invoice.payment_request.error.invalid_locale');
            return null;
        }

        $operation = fn (): ?Response => $this->saveQuote('send');
        return $this->manualEmailLocale !== null ? $this->manualEmailLocale->run($emailLocale, $operation) : $operation();
    }

    private function saveQuote(string $action): ?Response
    {
        // A save may be the first request after changing the client.
        $this->maybeAutoSelectContacts();
        $this->submitForm();

        $form = $this->getForm();

        if (! $form->isValid()) {
            // Totals already recalculated by PreReRender hook
            return null;
        }

        /** @var QuoteFormDTO $dto */
        $dto = $form->getData();

        // Convert DTO to Quote entity
        // If clientMode=New, manager creates unpersisted client
        // Client will be persisted via cascade when quote is saved
        if ($this->isEdit) {
            assert($this->quote instanceof Quote);

            $this->formManager->updateQuoteFromDTO($this->quote, $dto);
            $this->totalCalculator->calculateTotals($this->quote);

            if ('send' === $action) {
                $this->quoteMailer->send($this->quote);
            }

            if ('publish' === $action && $this->quoteStateMachine->can($this->quote, Graph::TRANSITION_PUBLISH)) {
                $this->quoteStateMachine->apply($this->quote, Graph::TRANSITION_PUBLISH);
            }

            $quoteId = $this->quote->getId();
            if ($quoteId instanceof Ulid && $this->featureGate->isEnabled(Feature::CustomFields->value) && $form->has('customFields')) {
                $this->customFieldFormWriter->write(
                    $form->get('customFields'),
                    CustomFieldTarget::QUOTE,
                    $quoteId,
                    $this->quote,
                );
            }

            $this->entityManager->flush();

            $this->addFlash('success', 'quote.action.edit.success');

            $url = $this->router->generate('_quotes_view', ['id' => $this->quote->getId()]);
            return $this->redirect($url);
        }

        $quote = $this->formManager->createQuoteFromDTO($dto);
        $quote->setAutomaticBillingNumber($this->initialBillingId !== null && $dto->quoteId === $this->initialBillingId);
        $this->totalCalculator->calculateTotals($quote);

        // Apply state transitions
        if (! $quote->getId() instanceof Ulid) {
            $this->quoteStateMachine->apply($quote, Graph::TRANSITION_NEW);
        }

        // Send the quote (publish and notify client)
        if ('send' === $action) {
            $this->quoteMailer->send($quote);
        }

        // Publish the quote (without sending)
        if ('publish' === $action && $this->quoteStateMachine->can($quote, Graph::TRANSITION_PUBLISH)) {
            $this->quoteStateMachine->apply($quote, Graph::TRANSITION_PUBLISH);
        }

        // Persist quote (client cascades if new)
        $this->entityManager->persist($quote);
        $this->entityManager->flush();

        $newQuoteId = $quote->getId();
        if ($newQuoteId instanceof Ulid && $this->featureGate->isEnabled(Feature::CustomFields->value) && $form->has('customFields')) {
            $this->customFieldFormWriter->write(
                $form->get('customFields'),
                CustomFieldTarget::QUOTE,
                $newQuoteId,
                $quote,
            );
            $this->entityManager->flush();
        }

        // Add flash message and redirect
        $this->addFlash('success', 'quote.action.create.success');

        $url = $this->router->generate('_quotes_view', ['id' => $quote->getId()]);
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

        // Skip calculation if we can't create a quote (incomplete data)
        if (! $this->canCalculateTotals()) {
            return '0';
        }

        // Create temporary quote to leverage Calculator
        try {
            $tempQuote = $this->formManager->createQuoteFromDTO($this->dto, true);
            $this->totalCalculator->calculateTotals($tempQuote);

            return (string) $this->calculator->calculateDiscount($tempQuote);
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

        if (! is_string($currentClientId) || $currentClientId === ''
            || ($this->formValues['clientMode'] ?? QuoteClientMode::Existing->value) !== QuoteClientMode::Existing->value
        ) {
            $this->previousClientId = null;
            // The dynamic contacts field does not exist in new-client mode.
            unset($this->formValues['users']);

            return;
        }

        if ($this->previousClientId === $currentClientId) {
            return;
        }

        $client = $this->findCompanyClient($currentClientId);
        $this->previousClientId = $client instanceof Client ? $currentClientId : null;
        $this->formValues['users'] = [];
        if (! $client instanceof Client) {
            return;
        }

        foreach ($client->getContacts() as $contact) {
            if ($contact->getCompanyId() === $client->getCompanyId()) {
                $this->formValues['users'][] = (string) $contact->getId();
            }
        }
    }

    private function findCompanyClient(mixed $value): ?Client
    {
        $companyId = $this->companySelector->getCompany();
        if (! $companyId instanceof Ulid || ! is_string($value) || $value === '') {
            return null;
        }

        try {
            $clientId = Ulid::fromString($value);
        } catch (InvalidArgumentException) {
            return null;
        }

        // Use a query (not find()) so an identity-map object from a different
        // company cannot bypass the current tenant filter.
        $client = $this->clientRepository->createQueryBuilder('c')
            ->where('c.id = :id')
            ->andWhere('c.company = :company')
            ->setParameter('id', $clientId, UlidType::NAME)
            ->setParameter('company', $companyId, UlidType::NAME)
            ->getQuery()
            ->getOneOrNullResult();

        return $client instanceof Client ? $client : null;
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
        $isTaxExempt = $this->systemConfig !== null && (string) $this->systemConfig->get('system/tax/exempt') === '1';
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
