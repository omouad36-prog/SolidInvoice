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

namespace SolidInvoice\QuoteBundle\Tests\Twig\Components;

use Brick\Math\Exception\MathException;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\ClientBundle\Test\Factory\ContactFactory;
use SolidInvoice\CoreBundle\Test\LiveComponentTest;
use SolidInvoice\QuoteBundle\DTO\QuoteFormDTO;
use SolidInvoice\QuoteBundle\Entity\Line;
use SolidInvoice\QuoteBundle\Entity\Quote;
use SolidInvoice\QuoteBundle\Twig\Components\CreateQuote;
use SolidInvoice\TaxBundle\Entity\Tax;
use Symfony\Component\HttpFoundation\RedirectResponse;

final class CreateQuoteTest extends LiveComponentTest
{
    public function testPreviewCalculatesBeforeClientSelection(): void
    {
        $dto = new QuoteFormDTO();
        $dto->lines->add(new Line()->setName('Test item')->setPrice(10000)->setQty(1));
        $component = $this->createLiveComponent(name: CreateQuote::class, data: ['dto' => $dto])->actingAs($this->getUser());
        $component->render();
        // Assert the rendered response: component() rehydrates LiveProps into a fresh
        // instance and the server-only DTO is not a LiveProp.
        $component->set('quote.lines.0.price', '100');
        $component->set('quote.lines.0.qty', '6');
        self::assertSame(200, $component->response()->getStatusCode());
        $crawler = $component->render()->crawler();
        self::assertMatchesRegularExpression('/600[.,]00/', $crawler->filter('.item-total-value')->first()->text());
        self::assertMatchesRegularExpression('/600[.,]00/', $crawler->filter('.totals-value')->first()->text());
        $component->set('quote.lines.0.qty', '2');
        $crawler = $component->render()->crawler();
        self::assertMatchesRegularExpression('/200[.,]00/', $crawler->filter('.item-total-value')->first()->text());
        self::assertMatchesRegularExpression('/200[.,]00/', $crawler->filter('.totals-value')->first()->text());
        $component->set('quote.lines.0.price', '125');
        $crawler = $component->render()->crawler();
        self::assertMatchesRegularExpression('/250[.,]00/', $crawler->filter('.totals-value')->first()->text());
    }

    public function testCanadianPilotQuoteCustomerSelectionSavesDraftAndContacts(): void
    {
        $client = ClientFactory::createOne([
            'company' => $this->company,
            'name' => 'Pilot QA Client',
            'currencyCode' => 'CAD',
        ]);
        $contact = ContactFactory::createOne([
            'company' => $this->company,
            'client' => $client,
            'firstName' => 'Pilot',
            'lastName' => 'Recipient',
            'email' => 'pilot-quote@example.com',
        ]);

        $dto = new QuoteFormDTO();
        $dto->lines->add(new Line()->setName('QA quote item')->setPrice(10000)->setQty(1));
        $component = $this->createLiveComponent(
            name: CreateQuote::class,
            data: ['dto' => $dto],
            client: $this->client,
        )->actingAs($this->getUser());
        $component->render();

        $component->set('quote.client', (string) $client->getId());
        self::assertStringContainsString('Pilot Recipient', $component->render()->toString());
        self::assertSame([(string) $contact->getId()], $component->component()->formValues['users']);
        $component->set('quote.quoteId', 'QA-PILOT-QUOTE');
        $component->call('saveDraft');
        self::assertInstanceOf(RedirectResponse::class, $this->client->getResponse());

        $em = self::getContainer()->get('doctrine')->getManager();
        $saved = $em->getRepository(Quote::class)->findOneBy(['quoteId' => 'QA-PILOT-QUOTE']);
        self::assertInstanceOf(Quote::class, $saved);
        self::assertSame((string) $client->getId(), (string) $saved->getClient()?->getId());
        self::assertSame(['pilot-quote@example.com'], $saved->getUsers()->map(static fn ($c) => $c->getEmail())->getValues());
    }

    public function testCreateQuote(): void
    {
        $dto = new QuoteFormDTO();

        $component = $this->createLiveComponent(
            name: CreateQuote::class,
            data: ['dto' => $dto]
        )->actingAs($this->getUser());

        $this->assertMatchesHtmlSnapshot($this->replaceChecksum($component->render()->toString()));
    }

    /**
     * @throws MathException
     */
    public function testCreateQuoteWithMultipleLines(): void
    {
        $dto = new QuoteFormDTO();
        $dto->lines->add(new Line()->setPrice(10000)->setQty(1));
        $dto->lines->add(new Line()->setPrice(10000)->setQty(1));

        $component = $this->createLiveComponent(
            name: CreateQuote::class,
            data: ['dto' => $dto]
        )->actingAs($this->getUser());

        $this->assertMatchesHtmlSnapshot($this->replaceChecksum($component->render()->toString()));
    }

    /**
     * @throws MathException
     */
    public function testCreateQuoteWithTaxRates(): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();

        $tax = new Tax()
            ->setName('VAT')
            ->setRate(20)
            ->setType(Tax::TYPE_INCLUSIVE);

        $em->persist($tax);

        $em->flush();

        $dto = new QuoteFormDTO();
        $dto->lines->add(new Line()->setPrice(10000)->setQty(1));

        $component = $this->createLiveComponent(
            name: CreateQuote::class,
            data: ['dto' => $dto]
        )->actingAs($this->getUser());

        $this->assertMatchesHtmlSnapshot($this->replaceChecksum($component->render()->toString()));
    }

    /**
     * Tests that contacts are auto-selected when a client is pre-selected.
     * The component's PostMount hook should auto-select all contacts.
     *
     * @throws MathException
     */
    public function testCreateQuoteWithPreselectedClientAutoSelectsContacts(): void
    {
        $client = ClientFactory::createOne([
            'name' => 'Test Client',
            'currencyCode' => 'USD',
        ]);

        ContactFactory::createOne([
            'firstName' => 'John',
            'lastName' => 'Doe',
            'email' => 'john@example.com',
            'client' => $client,
        ]);

        ContactFactory::createOne([
            'firstName' => 'Jane',
            'lastName' => 'Smith',
            'email' => 'jane@example.com',
            'client' => $client,
        ]);

        $dto = new QuoteFormDTO();
        $dto->client = $client;
        $dto->lines->add(new Line()->setPrice(10000)->setQty(1));

        $component = $this->createLiveComponent(
            name: CreateQuote::class,
            data: ['dto' => $dto]
        )->actingAs($this->getUser());

        $rendered = $component->render()
            ->toString();

        // Verify both contacts are displayed
        self::assertStringContainsString('John Doe', $rendered);
        self::assertStringContainsString('Jane Smith', $rendered);

        // Verify checkboxes are checked (contacts are selected by PostMount hook)
        self::assertStringContainsString('checked', $rendered);

        $this->assertMatchesHtmlSnapshot($this->replaceChecksum($this->replaceUuid($rendered)));
    }

    /**
     * Tests that the component correctly tracks previous client ID.
     * The PostMount hook should set previousClientId when auto-selecting contacts.
     */
    public function testPreviousClientIdIsTracked(): void
    {
        $client = ClientFactory::createOne([
            'name' => 'Test Client',
            'currencyCode' => 'USD',
        ]);

        ContactFactory::createOne([
            'firstName' => 'John',
            'lastName' => 'Doe',
            'email' => 'john@example.com',
            'client' => $client,
        ]);

        $dto = new QuoteFormDTO();
        $dto->client = $client;

        $component = $this->createLiveComponent(
            name: CreateQuote::class,
            data: ['dto' => $dto]
        )->actingAs($this->getUser());

        // Render the component
        $component->render();

        // Access the component instance to verify previousClientId is set
        $componentInstance = $component->component();

        self::assertInstanceOf(CreateQuote::class, $componentInstance);
        self::assertSame((string) $client->getId(), $componentInstance->previousClientId);
    }
}
