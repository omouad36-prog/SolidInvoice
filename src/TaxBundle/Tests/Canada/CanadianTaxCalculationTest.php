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

namespace SolidInvoice\TaxBundle\Tests\Canada;

use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\CoreBundle\Entity\Discount;
use SolidInvoice\InvoiceBundle\Entity\Line;
use SolidInvoice\TaxBundle\Calculator\InvoiceTaxCalculator;
use SolidInvoice\TaxBundle\Calculator\LineTaxCalculator;
use SolidInvoice\TaxBundle\Calculator\TaxCalculator;
use SolidInvoice\TaxBundle\Canada\CanadianTaxPresets;
use SolidInvoice\TaxBundle\Entity\LineTax;
use SolidInvoice\TaxBundle\Enum\TaxCategory;
use SolidInvoice\TaxBundle\Enum\TaxType;

final class CanadianTaxCalculationTest extends TestCase
{
    private TaxCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new TaxCalculator(
            new LineTaxCalculator(),
            new InvoiceTaxCalculator(),
        );
    }

    public function testOfficialCanadianProvincialPresetsAreAccurate(): void
    {
        $presets = CanadianTaxPresets::all();

        // Québec: GST 5% + QST 9.975% (both non-compound)
        self::assertCount(2, $presets['QC']['rates']);
        self::assertSame(5.0, $presets['QC']['rates'][0]['rate']);
        self::assertFalse($presets['QC']['rates'][0]['compound']);
        self::assertSame(9.975, $presets['QC']['rates'][1]['rate']);
        self::assertFalse($presets['QC']['rates'][1]['compound']);

        // Ontario: HST 13%
        self::assertSame(13.0, $presets['ON']['rates'][0]['rate']);

        // Nova Scotia: HST 14% (effective April 1, 2025)
        self::assertSame(14.0, $presets['NS']['rates'][0]['rate']);

        // NB, NL, PE: HST 15%
        self::assertSame(15.0, $presets['NB']['rates'][0]['rate']);
        self::assertSame(15.0, $presets['NL']['rates'][0]['rate']);
        self::assertSame(15.0, $presets['PE']['rates'][0]['rate']);

        // BC (5% + 7%), MB (5% + 7%), SK (5% + 6%)
        self::assertSame(7.0, $presets['BC']['rates'][1]['rate']);
        self::assertSame(7.0, $presets['MB']['rates'][1]['rate']);
        self::assertSame(6.0, $presets['SK']['rates'][1]['rate']);
    }

    public function testQuebecIndependentTaxCalculationOn100Cad(): void
    {
        $invoice = $this->createCadInvoiceWithQuebecTaxes(10000); // $100.00
        $result = $this->calculator->calculate($invoice);

        // GST 5% of $100.00 = $5.00 (500 cents)
        // QST 9.975% of $100.00 = $9.975 -> HalfUp rounds to $9.98 (998 cents)
        // Total tax = $14.98 (1498 cents), Total = $114.98 (11498 cents)
        self::assertTrue($result->subTotal->isEqualTo(BigDecimal::of(10000)));
        self::assertTrue($result->totalLineTax->isEqualTo(BigDecimal::of(1498)));
        self::assertTrue($result->total->isEqualTo(BigDecimal::of(11498)));
        self::assertCount(2, $result->summaryRows);
        self::assertTrue($result->summaryRows[0]->amount->isEqualTo(BigDecimal::of(500)));
        self::assertTrue($result->summaryRows[1]->amount->isEqualTo(BigDecimal::of(998)));
    }

    public function testQuebecHalfUpRoundingOn300CadMatchesCraAndRevenuQuebec(): void
    {
        $invoice = $this->createCadInvoiceWithQuebecTaxes(30000); // $300.00
        $result = $this->calculator->calculate($invoice);

        // GST 5% of $300.00 = $15.00 (1500 cents)
        // QST 9.975% of $300.00 = 2992.5 cents -> CRA/RQ HalfUp rounds to 2993 cents ($29.93)
        // Total = $344.93 (34493 cents)
        self::assertTrue($result->subTotal->isEqualTo(BigDecimal::of(30000)));
        self::assertTrue($result->summaryRows[0]->amount->isEqualTo(BigDecimal::of(1500)));
        self::assertTrue($result->summaryRows[1]->amount->isEqualTo(BigDecimal::of(2993)));
        self::assertTrue($result->totalLineTax->isEqualTo(BigDecimal::of(4493)));
        self::assertTrue($result->total->isEqualTo(BigDecimal::of(34493)));
    }

    public function testQuebecSixItemsAtOneHundredDollars(): void
    {
        $invoice = $this->createCadInvoiceWithQuebecTaxes(10000);
        $line = $invoice->getLines()->first();
        self::assertInstanceOf(Line::class, $line);
        $line->setQty(6);
        $result = $this->calculator->calculate($invoice);

        self::assertTrue($result->subTotal->isEqualTo(BigDecimal::of(60000)));
        self::assertTrue($result->totalLineTax->isEqualTo(BigDecimal::of(8985)));
        self::assertTrue($result->total->isEqualTo(BigDecimal::of(68985)));
    }

    public function testUnregisteredTaxExemptInvoiceHasZeroTax(): void
    {
        $invoice = new Invoice();
        $invoice->setCurrencyCode('CAD');

        $line = (new Line())
            ->setName('Consultation')
            ->setPrice(25000)
            ->setQty(1);
        $line->updateTotal();
        $invoice->addLine($line);

        $result = $this->calculator->calculate($invoice);

        self::assertTrue($result->subTotal->isEqualTo(BigDecimal::of(25000)));
        self::assertTrue($result->totalLineTax->isEqualTo(BigDecimal::zero()));
        self::assertTrue($result->total->isEqualTo(BigDecimal::of(25000)));
    }

    public function testCanadianPilotDiscountMixedTaxableAndExemptLines(): void
    {
        $invoice = $this->createCadInvoiceWithQuebecTaxes(10000);
        $invoice->addLine((new Line())->setName('Exempt item')->setPrice(10000)->setQty(1));
        $invoice->setDiscount((new Discount())->setType(Discount::TYPE_MONEY)->setValue(2000));
        $result = $this->calculator->calculate($invoice);

        self::assertTrue($result->subTotal->isEqualTo(BigDecimal::of(20000)));
        self::assertTrue($result->saleDiscount->isEqualTo(BigDecimal::of(2000)));
        // $10 discount allocated to each line; tax only on the $90 taxable item.
        self::assertTrue($result->summaryRows[0]->amount->isEqualTo(BigDecimal::of(450)));
        self::assertTrue($result->summaryRows[1]->amount->isEqualTo(BigDecimal::of(898)));
        self::assertTrue($result->total->isEqualTo(BigDecimal::of(19348)));
    }

    public function testCanadianPilotFractionalLineAndSmallPercentageDiscount(): void
    {
        $invoice = $this->createCadInvoiceWithQuebecTaxes(101);
        $line = $invoice->getLines()->first();
        self::assertInstanceOf(Line::class, $line);
        $line->setQty('0.5');
        // 1% stored by the CAD editor as 100 basis points (not 100%).
        $invoice->setDiscount((new Discount())->setType(Discount::TYPE_PERCENTAGE)->setCadFormValue(100));
        $result = $this->calculator->calculate($invoice);
        self::assertTrue($result->subTotal->isEqualTo(BigDecimal::of(51)));
        self::assertTrue($result->saleDiscount->isEqualTo(BigDecimal::of(1)));
        self::assertTrue($result->totalLineTax->isEqualTo(BigDecimal::of(8)));
        self::assertTrue($result->total->isEqualTo(BigDecimal::of(58)));
        $line->updateTotal();
        self::assertTrue($line->getTotal()->isEqualTo(BigDecimal::of(51)));
    }

    public function testCanadianPilotLegacyTaxBreakdownRemainsUnchanged(): void
    {
        $invoice = $this->createCadInvoiceWithQuebecTaxes(60000);
        $invoice->setCanadianSaleDiscountPolicy(false);
        $invoice->setDiscount((new Discount())->setType(Discount::TYPE_PERCENTAGE)->setValue(10));
        $result = $this->calculator->calculate($invoice);
        self::assertNull($result->saleDiscount);
        self::assertTrue($result->totalLineTax->isEqualTo(BigDecimal::of(8985)));
        self::assertTrue($result->total->isEqualTo(BigDecimal::of(68985)));
    }

    private function createCadInvoiceWithQuebecTaxes(int $priceCents): Invoice
    {
        $invoice = new Invoice();
        $invoice->setCurrencyCode('CAD');

        $line = (new Line())
            ->setName('Services professionnels')
            ->setPrice($priceCents)
            ->setQty(1);

        $gst = (new LineTax())
            ->setNameSnapshot('TPS')
            ->setRateSnapshot('5.0000')
            ->setTypeSnapshot(TaxType::Exclusive)
            ->setCategorySnapshot(TaxCategory::Standard)
            ->setCompound(false)
            ->setSequence(0);

        $qst = (new LineTax())
            ->setNameSnapshot('TVQ')
            ->setRateSnapshot('9.9750')
            ->setTypeSnapshot(TaxType::Exclusive)
            ->setCategorySnapshot(TaxCategory::Standard)
            ->setCompound(false)
            ->setSequence(1);

        $line->addTax($gst);
        $line->addTax($qst);
        $line->updateTotal();

        $invoice->addLine($line);

        return $invoice;
    }
}
