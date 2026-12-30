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

namespace SolidInvoice\InvoiceBundle\Tests\Twig\Components;

use Carbon\CarbonImmutable;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\ClientBundle\Test\Factory\ContactFactory;
use SolidInvoice\CoreBundle\Test\LiveComponentTest;
use SolidInvoice\InvoiceBundle\DTO\InvoiceFormDTO;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\Line;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\InvoiceBundle\Enum\PaymentTerms;
use SolidInvoice\InvoiceBundle\Manager\InvoiceFormManager;
use SolidInvoice\InvoiceBundle\Twig\Components\CreateInvoice;

final class CanadianPilotInvoiceCalendarDateTest extends LiveComponentTest
{
    public function testCanadianPilotCalendarDatesRoundTripThroughInvoiceEditor(): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $customer = ClientFactory::createOne([
            'name' => 'Calendar Date QA',
            'currencyCode' => 'CAD',
            'paymentTerms' => PaymentTerms::Net30,
        ]);
        $contact = ContactFactory::createOne([
            'client' => $customer,
            'email' => 'calendar-qa@example.com',
        ]);

        $dto = new InvoiceFormDTO();
        $dto->invoiceDate = CarbonImmutable::parse('2026-12-29', 'UTC');
        $dto->client = $customer;
        $dto->users->add($contact);
        $dto->paymentTerms = PaymentTerms::Net30;
        $dto->lines->add(new Line()->setName('Calendar QA service')->setPrice(10000)->setQty(1));

        $create = $this->createLiveComponent(
            name: CreateInvoice::class,
            data: ['dto' => $dto],
            client: $this->client,
        )->actingAs($this->getUser());

        $create->set('invoice.invoiceId', 'QA-CALENDAR-PILOT');
        $create->set('invoice.invoiceDate', '2026-12-30');
        $create->set('invoice.paymentTerms', PaymentTerms::Net30->value);
        self::assertSame('2026-12-30', $create->component()->formValues['invoiceDate']);
        self::assertSame('2027-01-29', $create->component()->formValues['due']);
        $create->call('saveDraft');

        $em->clear();
        $invoice = $em->getRepository(Invoice::class)->findOneBy(['invoiceId' => 'QA-CALENDAR-PILOT']);
        self::assertInstanceOf(Invoice::class, $invoice);
        self::assertSame(InvoiceStatus::Draft, $invoice->getStatus());
        self::assertSame('2026-12-30', $invoice->getInvoiceDate()->format('Y-m-d'));
        self::assertSame('2027-01-29', $invoice->getDue()?->format('Y-m-d'));
        $id = $invoice->getId();

        $formManager = self::getContainer()->get(InvoiceFormManager::class);
        $edit = $this->createLiveComponent(
            name: CreateInvoice::class,
            data: ['dto' => $formManager->createDTOFromInvoice($invoice), 'isEdit' => true, 'invoice' => $invoice],
            client: $this->client,
        )->actingAs($this->getUser());

        self::assertSame('2026-12-30', $edit->component()->formValues['invoiceDate']);
        self::assertSame('2027-01-29', $edit->component()->formValues['due']);
        $edit->set('invoice.invoiceDate', '2026-12-31');
        self::assertSame('2027-01-30', $edit->component()->formValues['due']);
        $edit->set('invoice.invoiceDate', '2026-12-30');
        $edit->call('saveUpdate');

        $em->clear();
        $reloaded = $em->find(Invoice::class, $id);
        self::assertInstanceOf(Invoice::class, $reloaded);
        self::assertSame('2026-12-30', $reloaded->getInvoiceDate()->format('Y-m-d'));
        self::assertSame('2027-01-29', $reloaded->getDue()?->format('Y-m-d'));
    }
}
