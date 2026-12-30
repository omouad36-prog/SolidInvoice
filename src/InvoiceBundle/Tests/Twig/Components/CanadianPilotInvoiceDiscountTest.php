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

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\ClientBundle\Test\Factory\ContactFactory;
use SolidInvoice\CoreBundle\Test\LiveComponentTest;
use SolidInvoice\CoreBundle\Entity\Discount;
use SolidInvoice\InvoiceBundle\DTO\InvoiceFormDTO;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\Line;
use SolidInvoice\InvoiceBundle\Enum\PaymentTerms;
use SolidInvoice\InvoiceBundle\Twig\Components\CreateInvoice;
use SolidInvoice\TaxBundle\Entity\LineTax;
use SolidInvoice\TaxBundle\Entity\Tax;

final class CanadianPilotInvoiceDiscountTest extends LiveComponentTest
{
    public function testCanadianPilotDiscountEditorMatchesPersistedInvoice(): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $customer = ClientFactory::createOne(['name' => 'Financial QA', 'currencyCode' => 'CAD', 'paymentTerms' => PaymentTerms::Net30]);
        $contact = ContactFactory::createOne(['client' => $customer, 'email' => 'financial-qa@example.com']);
        $line = (new Line())->setName('QA product')->setPrice(10000)->setQty(6);
        foreach (['TPS' => 5, 'TVQ' => 9.975] as $name => $rate) {
            $tax = (new Tax())->setName($name)->setRate($rate)->setType(Tax::TYPE_EXCLUSIVE);
            $em->persist($tax);
            $snapshot = new LineTax();
            $snapshot->snapshotFrom($tax);
            $snapshot->setSequence($name === 'TPS' ? 0 : 1);
            $line->addTax($snapshot);
        }
        $em->flush();

        $dto = new InvoiceFormDTO();
        $dto->invoiceDate = CarbonImmutable::parse('2026-12-30', 'UTC');
        $dto->client = $customer;
        $dto->users->add($contact);
        $dto->lines->add($line);
        $dto->paymentTerms = PaymentTerms::Net30;

        $component = $this->createLiveComponent(
            name: CreateInvoice::class,
            data: ['dto' => $dto],
            client: $this->client,
        )->actingAs($this->getUser());
        $component->render();
        $component->set('invoice.discount.type', Discount::TYPE_PERCENTAGE);
        $component->set('invoice.discount.value', '10');
        $component->set('invoice.invoiceId', 'QA-DISCOUNT-PILOT');
        self::assertMatchesRegularExpression('/620[.,]87/', $component->render()->crawler()->filter('.totals-row-total .totals-value')->text());
        $component->set('invoice.discount.type', Discount::TYPE_MONEY);
        $component->set('invoice.discount.value', '60');
        self::assertMatchesRegularExpression('/620[.,]87/', $component->render()->crawler()->filter('.totals-row-total .totals-value')->text());
        $component->call('saveDraft');
        $em->clear();
        $invoice = $em->getRepository(Invoice::class)->findOneBy(['invoiceId' => 'QA-DISCOUNT-PILOT']);
        self::assertInstanceOf(Invoice::class, $invoice);
        self::assertTrue($invoice->getBaseTotal()->isEqualTo(BigDecimal::of(60000)));
        self::assertTrue($invoice->getTax()->isEqualTo(BigDecimal::of(8087)));
        self::assertTrue($invoice->getTotal()->isEqualTo(BigDecimal::of(62087)));
    }
}
