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

namespace SolidInvoice\CoreBundle\Tests\Generator\BillingIdGenerator;

use PHPUnit\Framework\Attributes\CoversClass;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Test\Factory\CompanyFactory;
use SolidInvoice\CoreBundle\Generator\BillingIdGenerator\AutoIncrementIdGenerator;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\InvoiceBundle\Test\Factory\InvoiceFactory;
use SolidInvoice\QuoteBundle\Entity\Quote;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

#[CoversClass(AutoIncrementIdGenerator::class)]
final class AutoIncrementIdGeneratorTest extends KernelTestCase
{
    use EnsureApplicationInstalled;

    public function testItGeneratesTheSameIdWhenNotSavingAnyEntities(): void
    {
        $generator = $this->generator();

        self::assertSame('1', $generator->generate(new Invoice(), ['field' => 'invoiceId']));
        self::assertSame('1', $generator->generate(new Invoice(), ['field' => 'invoiceId']));

        self::assertSame('1', $generator->generate(new Quote(), ['field' => 'quoteId']));
        self::assertSame('1', $generator->generate(new Quote(), ['field' => 'quoteId']));
    }

    public function testItIncrementsTheId(): void
    {
        $client = ClientFactory::new([]);

        $this->createLegacyInvoice(['client' => $client, 'invoiceId' => '1']);

        $generator = $this->generator();

        self::assertSame('2', $generator->generate(new Invoice(), ['field' => 'invoiceId']));

        $this->createLegacyInvoice(['client' => $client, 'invoiceId' => '2']);

        self::assertSame('3', $generator->generate(new Invoice(), ['field' => 'invoiceId']));

        $this->createLegacyInvoice(['client' => $client, 'invoiceId' => '101']);

        self::assertSame('102', $generator->generate(new Invoice(), ['field' => 'invoiceId']));
        self::assertSame('1', $generator->generate(new Quote(), ['field' => 'quoteId']));
    }

    public function testItIncrementsTheIdWithPrefix(): void
    {
        $client = ClientFactory::new([]);

        $this->createLegacyInvoice(['client' => $client, 'invoiceId' => 'INV-1']);

        $generator = $this->generator();

        self::assertSame('2', $generator->generate(new Invoice(), ['field' => 'invoiceId', 'prefix' => 'INV-', 'suffix' => '']));

        $this->createLegacyInvoice(['client' => $client, 'invoiceId' => 'INV-2']);

        self::assertSame('3', $generator->generate(new Invoice(), ['field' => 'invoiceId', 'prefix' => 'INV-', 'suffix' => '']));

        $this->createLegacyInvoice(['client' => $client, 'invoiceId' => 'INV-101']);

        self::assertSame('102', $generator->generate(new Invoice(), ['field' => 'invoiceId', 'prefix' => 'INV-', 'suffix' => '']));
    }

    public function testItIncrementsTheIdWithSuffix(): void
    {
        $client = ClientFactory::new([]);

        $this->createLegacyInvoice(['client' => $client, 'invoiceId' => '1-00']);

        $generator = $this->generator();

        self::assertSame('2', $generator->generate(new Invoice(), ['field' => 'invoiceId', 'prefix' => '', 'suffix' => '-00']));

        $this->createLegacyInvoice(['client' => $client, 'invoiceId' => '2-00']);

        self::assertSame('3', $generator->generate(new Invoice(), ['field' => 'invoiceId', 'prefix' => '', 'suffix' => '-00']));

        $this->createLegacyInvoice(['client' => $client, 'invoiceId' => '101-00']);

        self::assertSame('102', $generator->generate(new Invoice(), ['field' => 'invoiceId', 'prefix' => '', 'suffix' => '-00']));
    }

    public function testItIncrementsTheIdWithPrefixAndSuffix(): void
    {
        $client = ClientFactory::new([]);

        $this->createLegacyInvoice(['client' => $client, 'invoiceId' => 'INV-1-00']);

        $generator = $this->generator();

        self::assertSame('2', $generator->generate(new Invoice(), ['field' => 'invoiceId', 'prefix' => 'INV-', 'suffix' => '-00']));

        $this->createLegacyInvoice(['client' => $client, 'invoiceId' => 'INV-2-00']);

        self::assertSame('3', $generator->generate(new Invoice(), ['field' => 'invoiceId', 'prefix' => 'INV-', 'suffix' => '-00']));

        $this->createLegacyInvoice(['client' => $client, 'invoiceId' => 'INV-101-00']);

        self::assertSame('102', $generator->generate(new Invoice(), ['field' => 'invoiceId', 'prefix' => 'INV-', 'suffix' => '-00']));
    }

    public function testCustomNumbersDoNotAdvanceAutomaticSequence(): void
    {
        $generator = $this->generator();
        InvoiceFactory::createOne(['invoiceId' => 'QA-20261230']);
        InvoiceFactory::createOne(['invoiceId' => '90000000']);

        self::assertSame('1', $generator->generate(new Invoice(), []));
        InvoiceFactory::createOne(['invoiceId' => '1']);
        self::assertSame('2', $generator->generate(new Invoice(), []));
        self::assertSame('2', $generator->allocate(new Invoice(), []));
        self::assertSame('3', $generator->generate(new Invoice(), []));
    }

    public function testStalePreviewsAreAllocatedDistinctNumbersAndCountersAreCompanyScoped(): void
    {
        $generator = $this->generator();
        self::assertSame('1', $generator->generate(new Invoice(), []));
        self::assertSame('1', $generator->generate(new Invoice(), []));

        $first = InvoiceFactory::createOne(['invoiceId' => '1', 'automaticBillingNumber' => true]);
        $second = InvoiceFactory::createOne(['invoiceId' => '1', 'automaticBillingNumber' => true]);
        self::assertSame('1', $first->getInvoiceId());
        self::assertSame('2', $second->getInvoiceId());
        self::assertSame('3', $generator->generate(new Invoice(), []));
        self::assertSame('1', $generator->allocate(new Quote(), []));

        $another = CompanyFactory::createOne();
        self::getContainer()->get(CompanySelector::class)->switchCompany($another->getId());
        self::assertSame('1', $generator->generate(new Invoice(), []));
        self::assertSame('1', $generator->generate(new Quote(), []));
        self::assertSame('3', $generator->generate((new Invoice())->setCompany($this->company), []));
    }

    public function testDuplicateLegacyNumberIsPreservedAndNotReused(): void
    {
        $this->createLegacyInvoice(['invoiceId' => '2']);
        $second = $this->createLegacyInvoice(['invoiceId' => 'legacy-other']);
        $connection = self::getContainer()->get('doctrine')->getConnection();
        $connection->executeStatement(
            'UPDATE invoices SET invoice_id = :number WHERE id = :id',
            ['number' => '2', 'id' => $second->getId()],
            ['id' => UlidType::NAME],
        );

        self::assertSame('3', $this->generator()->allocate(new Invoice(), []));
        self::assertSame(2, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM invoices WHERE company_id = :company AND invoice_id = :number',
            ['company' => $this->company->getId(), 'number' => '2'],
            ['company' => UlidType::NAME],
        ));
    }

    public function testLegacyHighNumericDraftDoesNotAdvanceAnIssuedSequence(): void
    {
        $this->createLegacyInvoice(['invoiceId' => '2']);
        $draft = $this->createLegacyInvoice(['invoiceId' => '90000000', 'status' => InvoiceStatus::Draft]);
        $generator = $this->generator();

        self::assertSame('3', $generator->generate(new Invoice(), []));
        self::assertSame('3', $generator->allocate(new Invoice(), []));
        self::assertSame('4', $generator->generate(new Invoice(), []));
        self::assertSame('90000000', $draft->getInvoiceId());
    }

    public function testDuplicateManualNumberIsRejected(): void
    {
        InvoiceFactory::createOne(['invoiceId' => 'MANUAL-001']);
        $this->expectException(ConflictHttpException::class);
        InvoiceFactory::createOne(['invoiceId' => 'MANUAL-001']);
    }

    private function generator(): AutoIncrementIdGenerator
    {
        return new AutoIncrementIdGenerator(
            self::getContainer()->get('doctrine'),
            self::getContainer()->get(CompanySelector::class),
        );
    }

    /**
     * Model documents from before the migration, when provenance was unknown.
     * @param array<string, mixed> $attributes
     */
    private function createLegacyInvoice(array $attributes): Invoice
    {
        $invoice = InvoiceFactory::createOne($attributes + ['status' => InvoiceStatus::Pending]);
        self::getContainer()->get('doctrine')->getConnection()->executeStatement(
            'UPDATE invoices SET billing_number_automatic = NULL, billing_number_claim = NULL WHERE id = :id',
            ['id' => $invoice->getId()],
            ['id' => UlidType::NAME],
        );

        return $invoice;
    }
}
