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

namespace SolidInvoice\QuoteBundle\Manager;

use InvalidArgumentException;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Entity\Contact;
use SolidInvoice\CoreBundle\Entity\LineInterface;
use SolidInvoice\QuoteBundle\DTO\QuoteFormDTO;
use SolidInvoice\QuoteBundle\Entity\Quote;
use SolidInvoice\QuoteBundle\Enum\QuoteClientMode;
use SolidInvoice\SettingsBundle\SystemConfig;
use SolidInvoice\TaxBundle\Entity\InvoiceTax;
use SolidInvoice\TaxBundle\Entity\Tax;

/**
 * Manager for handling Quote form DTO transformations
 */
final readonly class QuoteFormManager
{
    public function __construct(
        private SystemConfig $systemConfig,
    ) {
    }

    /**
     * Creates a new Quote entity from DTO
     * Returns an unsaved Quote entity (client is unpersisted if mode=New)
     * Caller must persist the quote (client will cascade)
     */
    public function createQuoteFromDTO(QuoteFormDTO $dto, bool $preview = false): Quote
    {
        $quote = new Quote();

        // Resolve client (existing or create new unpersisted one)
        // Preview is transient and cannot be saved without normal client validation.
        $client = $preview ? $dto->getResolvedClient() : $this->resolveClient($dto);
        $quote->setClient($client);
        if ($preview) {
            $quote->setCurrencyCode(($client?->getCurrency() ?? $this->systemConfig->getCurrency())->getCode());
        }

        // Map DTO fields to entity
        $quote->setQuoteId($dto->quoteId);
        $quote->setDue($dto->due);
        if ($dto->discount instanceof \SolidInvoice\CoreBundle\Entity\Discount) {
            $quote->setDiscount($dto->discount);
        }
        $quote->setTerms($dto->terms);
        $quote->setNotes($dto->notes);
        $quote->setTotal($dto->total);
        $quote->setBaseTotal($dto->baseTotal);
        $quote->setTax($dto->tax);

        // Sync lines collection
        if ($preview) {
            foreach ($dto->lines as $sourceLine) {
                foreach ($sourceLine->getTaxes() as $lineTax) {
                    $tax = $lineTax->getTax();
                    if ($lineTax->getSnapshottedAt() === null && $tax instanceof Tax) {
                        $lineTax->snapshotFrom($tax);
                    }
                }
                $sourceLine->updateTotal();

                $previewLine = (new \SolidInvoice\QuoteBundle\Entity\Line())
                    ->setName($sourceLine->getName())
                    ->setDescription($sourceLine->getDescription())
                    ->setPrice($sourceLine->getPrice())
                    ->setQty($sourceLine->getQty());

                foreach ($sourceLine->getTaxes() as $lineTax) {
                    $tax = $lineTax->getTax();
                    $previewTax = new \SolidInvoice\TaxBundle\Entity\LineTax();
                    if ($tax instanceof Tax) {
                        $previewTax->snapshotFrom($tax);
                    } elseif ($lineTax->getNameSnapshot() !== null && $lineTax->getNameSnapshot() !== '') {
                        $previewTax
                            ->setNameSnapshot($lineTax->getNameSnapshot())
                            ->setRateSnapshot($lineTax->getRateSnapshot())
                            ->setCategorySnapshot($lineTax->getCategorySnapshot())
                            ->setTypeSnapshot($lineTax->getTypeSnapshot())
                            ->setCompound($lineTax->isCompound());
                    } else {
                        continue;
                    }

                    $previewTax->setSequence($lineTax->getSequence());
                    $previewLine->addTax($previewTax);
                }

                $previewLine->updateTotal();
                $quote->addLine($previewLine);
            }

            foreach ($dto->invoiceTaxes as $sourceInvoiceTax) {
                $this->ensureInvoiceTaxSnapshot($sourceInvoiceTax);
                $tax = $sourceInvoiceTax->getTax();
                $previewInvoiceTax = new InvoiceTax();
                if ($tax instanceof Tax) {
                    $previewInvoiceTax->snapshotFrom($tax);
                } elseif ($sourceInvoiceTax->getNameSnapshot() !== null && $sourceInvoiceTax->getNameSnapshot() !== '') {
                    $previewInvoiceTax
                        ->setNameSnapshot($sourceInvoiceTax->getNameSnapshot())
                        ->setRateSnapshot($sourceInvoiceTax->getRateSnapshot())
                        ->setCategorySnapshot($sourceInvoiceTax->getCategorySnapshot())
                        ->setTypeSnapshot($sourceInvoiceTax->getTypeSnapshot());
                } else {
                    continue;
                }

                $previewInvoiceTax
                    ->setDirection($sourceInvoiceTax->getDirection())
                    ->setSequence($sourceInvoiceTax->getSequence())
                    ->setNote($sourceInvoiceTax->getNote());

                $quote->addInvoiceTax($previewInvoiceTax);
            }

            return $quote;
        }

        foreach ($dto->lines as $line) {
            foreach ($line->getTaxes() as $lineTax) {
                $tax = $lineTax->getTax();
                if ($lineTax->getSnapshottedAt() === null && $tax instanceof Tax) {
                    $lineTax->snapshotFrom($tax);
                }
            }
            $line->updateTotal();
            $quote->addLine($line);
        }

        // Sync invoice-level taxes (withholding / surcharges / informational)
        foreach ($dto->invoiceTaxes as $invoiceTax) {
            $this->ensureInvoiceTaxSnapshot($invoiceTax);
            $quote->addInvoiceTax($invoiceTax);
        }

        // Sync users collection
        // If new client mode, add the newly created contact from the client
        if ($dto->clientMode === QuoteClientMode::NewClient) {
            foreach ($client->getContacts() as $contact) {
                $quote->addUser($contact);
            }
        } else {
            // Existing client mode - use selected contacts from DTO
            foreach ($dto->users as $user) {
                $quote->addUser($user);
            }
        }

        return $quote;
    }

    /**
     * Updates an existing Quote from DTO
     * If clientMode=New, the client is unpersisted and cascades when the quote is flushed
     */
    public function updateQuoteFromDTO(Quote $quote, QuoteFormDTO $dto): void
    {
        // Explicitly editing a quote invalidates previous client response links.
        $quote->rotateClientResponseRevision();
        $client = $this->resolveClient($dto);
        $quote->setClient($client);
        if (in_array($quote->getStatusValue(), [null, 'new', 'draft'], true)) {
            $quote->setCanadianSaleDiscountPolicy(true);
        }

        $quote->setQuoteId($dto->quoteId);
        $quote->setDue($dto->due);
        $quote->setDiscount($dto->discount);
        $quote->setTerms($dto->terms);
        $quote->setNotes($dto->notes);
        $quote->setTotal($dto->total);
        $quote->setBaseTotal($dto->baseTotal);
        $quote->setTax($dto->tax);

        // Sync lines collection. The DTO's order is the order the user just saw, so the
        // lines are unplaced before being re-added and addLine() appends them in that order —
        // otherwise the positions they arrived with would decide, and a reorder would not stick.
        $quote->getLines()->clear();
        foreach ($dto->lines as $line) {
            foreach ($line->getTaxes() as $lineTax) {
                $tax = $lineTax->getTax();
                if ($lineTax->getSnapshottedAt() === null && $tax instanceof Tax) {
                    $lineTax->snapshotFrom($tax);
                }
            }
            $line->updateTotal();
            $quote->addLine($line->setPosition(LineInterface::UNPLACED));
        }

        // Sync invoice-level taxes
        foreach ($quote->getInvoiceTaxes() as $existing) {
            if (! $dto->invoiceTaxes->contains($existing)) {
                $quote->removeInvoiceTax($existing);
            }
        }

        foreach ($dto->invoiceTaxes as $invoiceTax) {
            $this->ensureInvoiceTaxSnapshot($invoiceTax);
            $quote->addInvoiceTax($invoiceTax);
        }

        // Sync users collection
        $quote->getUsers()->clear();
        $users = $dto->clientMode === QuoteClientMode::NewClient ? $client->getContacts() : $dto->users;
        foreach ($users as $user) {
            $quote->addUser($user);
        }
    }

    private function ensureInvoiceTaxSnapshot(InvoiceTax $invoiceTax): void
    {
        if ($invoiceTax->getSnapshottedAt() instanceof \DateTimeInterface) {
            return;
        }

        $tax = $invoiceTax->getTax();
        if ($tax instanceof Tax) {
            $invoiceTax->snapshotFrom($tax);
        }
    }

    /**
     * Creates DTO from Quote entity for editing
     */
    public function createDTOFromQuote(Quote $quote): QuoteFormDTO
    {
        $dto = new QuoteFormDTO();

        // Always use Existing mode when editing
        $dto->clientMode = QuoteClientMode::Existing;
        $dto->client = $quote->getClient();

        // Map entity fields to DTO
        $dto->quoteId = $quote->getQuoteId();
        $dto->due = $quote->getDue();
        $dto->discount = $quote->getDiscount();
        $dto->terms = $quote->getTerms();
        $dto->notes = $quote->getNotes();
        $dto->total = (string) $quote->getTotal();
        $dto->baseTotal = (string) $quote->getBaseTotal();
        $dto->tax = (string) $quote->getTax();

        // Copy collections
        foreach ($quote->getLines() as $line) {
            $dto->lines->add($line);
        }

        foreach ($quote->getUsers() as $user) {
            $dto->users->add($user);
        }

        foreach ($quote->getInvoiceTaxes() as $invoiceTax) {
            $dto->invoiceTaxes->add($invoiceTax);
        }

        return $dto;
    }

    /**
     * Resolves client from DTO - returns existing client or creates new unpersisted one
     */
    private function resolveClient(QuoteFormDTO $dto): Client
    {
        if ($dto->clientMode === QuoteClientMode::Existing) {
            if (! $dto->client instanceof Client) {
                throw new InvalidArgumentException('Client is required when clientMode is Existing');
            }

            return $dto->client;
        }

        // Mode is New - create unpersisted client
        return $this->createClientFromDTO($dto);
    }

    /**
     * Creates an unpersisted Client entity from inline DTO fields
     * Client will be persisted later via cascade when quote is saved
     */
    private function createClientFromDTO(QuoteFormDTO $dto): Client
    {
        if (! $dto->hasInlineClientData()) {
            throw new InvalidArgumentException('Inline client data is incomplete');
        }

        $client = new Client();
        $client->setName($dto->newClientName);

        // Set currency from system config
        $currency = $this->systemConfig->getCurrency();
        $client->setCurrency($currency);

        // Create contact and associate with client
        $contact = new Contact();
        $contact->setFirstName($dto->newContactFirstName);
        $contact->setLastName($dto->newContactLastName);
        $contact->setEmail($dto->newContactEmail);
        $contact->setClient($client);

        // Add contact to client (cascade will persist)
        $client->addContact($contact);

        // Return unpersisted client - will be saved via cascade
        return $client;
    }
}
