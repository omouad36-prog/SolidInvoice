<?php

declare(strict_types=1);

namespace SolidInvoice\CoreBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\CoreBundle\Billing\LineName;
use SolidInvoice\CoreBundle\Billing\TotalCalculator;
use SolidInvoice\CoreBundle\Entity\StorefrontRequest;
use SolidInvoice\CoreBundle\Generator\BillingIdGenerator;
use SolidInvoice\QuoteBundle\DTO\QuoteFormDTO;
use SolidInvoice\QuoteBundle\Entity\Line;
use SolidInvoice\QuoteBundle\Entity\Quote;
use SolidInvoice\QuoteBundle\Enum\QuoteClientMode;
use SolidInvoice\QuoteBundle\Manager\QuoteFormManager;
use SolidInvoice\QuoteBundle\Model\Graph;
use SolidInvoice\SaasBundle\Feature\Feature;
use SolidInvoice\TaxBundle\Entity\LineTax;
use SolidInvoice\TaxBundle\Enum\TaxCategory;
use SolidInvoice\TaxBundle\Enum\TaxType;
use SolidWorx\Platform\PlatformBundle\Feature\FeatureGate;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Bridge\Doctrine\Types\UlidType;

final readonly class StorefrontQuoteDraft
{
    public function __construct(
        private EntityManagerInterface $em,
        private QuoteFormManager $formManager,
        private BillingIdGenerator $billingIds,
        private TotalCalculator $calculator,
        private WorkflowInterface $quoteStateMachine,
        private FeatureGate $featureGate,
        private StorefrontEligibility $eligibility,
    ) {
    }

    /**
     * Called only by the merchant POST while the request is locked. It never
     * publishes, sends, books, collects money or modifies an existing document.
     */
    public function create(StorefrontRequest $request): ?Quote
    {
        if (! $this->featureGate->isEnabled(Feature::Quotes->value) || ! $this->eligibility->allows($request->company)) {
            return null;
        }
        $dto = new QuoteFormDTO();
        $matches = $this->em->getRepository(Client::class)->createQueryBuilder('c')
            ->innerJoin('c.contacts', 'contact')
            ->where('c.company = :company AND LOWER(contact.email) = :email')
            ->setParameter('company', $request->company->getId(), UlidType::NAME)
            ->setParameter('email', $request->email)
            ->setMaxResults(2)
            ->getQuery()->getResult();
        if (count($matches) > 1) {
            return null; // Ambiguous customer identity: use the ordinary quote editor.
        }
        if (count($matches) === 1) {
            $client = $matches[0];
            if ($client->getCurrency()->getCode() !== 'CAD') {
                return null;
            }
            $dto->clientMode = QuoteClientMode::Existing;
            $dto->client = $client;
            foreach ($client->getContacts() as $contact) {
                if (mb_strtolower((string) $contact->getEmail()) === $request->email && $contact->getCompanyId() === $client->getCompanyId()) {
                    $dto->users->add($contact);
                }
            }
        } else {
            $dto->clientMode = QuoteClientMode::NewClient;
            $dto->newClientName = $request->name;
            if ($this->em->getRepository(Client::class)->findOneBy(['name' => $request->name, 'company' => $request->company]) !== null) {
                $dto->newClientName = mb_substr($request->name, 0, 90) . ' (' . $request->id->toBase32() . ')';
            }
            $dto->newContactFirstName = $request->name;
            $dto->newContactLastName = '';
            $dto->newContactEmail = $request->email;
        }

        $snapshot = $request->productSnapshot;
        $line = (new Line())
            ->setName(mb_substr((string) ($snapshot['name'] ?? 'Service request / Demande de service'), 0, LineName::MAX_LENGTH))
            ->setDescription(implode("\n", array_filter([
                $snapshot['description'] ?? '',
                $snapshot['size'] ?? '',
                $snapshot['colour'] ?? '',
                $request->details,
                $request->preferredTime ?? '',
            ])))
            ->setQty($request->quantity ?? 1)
            ->setPrice((string) ($snapshot['price'] ?? '0'));
        $line->setCompany($request->company);
        foreach (($snapshot['taxes'] ?? []) as $sequence => $tax) {
            $lineTax = (new LineTax())
                ->setNameSnapshot($tax['name'])
                ->setRateSnapshot($tax['rate'])
                ->setCategorySnapshot(TaxCategory::from($tax['category']))
                ->setTypeSnapshot(TaxType::from($tax['type']))
                ->setCompound($tax['compound'])
                ->setSequence($sequence)
                ->freeze();
            $lineTax->setCompany($request->company);
            $line->addTax($lineTax);
        }
        $dto->lines->add($line);
        // Guest email / phone are not verified. Keep them visible for manual review.
        $dto->notes = 'Website request / Demande web ' . $request->id->toBase32() . "\n" .
            $request->name . "\n" . $request->email . "\n" . $request->phone .
            "\nReview before sending / À vérifier avant l’envoi.";
        $quote = $this->formManager->createQuoteFromDTO($dto);
        $quote->setCompany($request->company);
        $quote->setQuoteId($this->billingIds->generate($quote, ['field' => 'quoteId']));
        $quote->setCurrencyCode('CAD');
        if ($dto->clientMode === QuoteClientMode::NewClient && $quote->getClient() instanceof Client) {
            $client = $quote->getClient();
            $client->setCompany($request->company);
            $client->setPhone($request->phone);
            foreach ($client->getContacts() as $contact) {
                $contact->setCompany($request->company);
            }
        }
        $this->quoteStateMachine->apply($quote, Graph::TRANSITION_NEW);
        $this->calculator->calculateTotals($quote);
        $this->em->persist($quote);

        return $quote;
    }
}
