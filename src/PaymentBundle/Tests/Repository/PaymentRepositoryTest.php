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

namespace SolidInvoice\PaymentBundle\Tests\Repository;

use Brick\Math\BigInteger;
use Brick\Math\Exception\MathException;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DateTime;
use DateTimeImmutable;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\Attributes\CoversClass;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\CoreBundle\Service\FinancialReportService;
use SolidInvoice\CoreBundle\Test\Traits\DoctrineTestTrait;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Test\Factory\InvoiceFactory;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Repository\PaymentRepository;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentFactory;
use SolidInvoice\PaymentBundle\Test\Factory\PaymentMethodFactory;
use SolidInvoice\SettingsBundle\SystemConfig;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[CoversClass(PaymentRepository::class)]
final class PaymentRepositoryTest extends KernelTestCase
{
    use DoctrineTestTrait;

    public function testGetTotalPaidForInvoice(): void
    {
        $client = ClientFactory::createOne();
        $invoice = InvoiceFactory::createOne(['client' => $client]);
        PaymentFactory::createOne([
            'invoice' => $invoice,
            'client' => $client,
            'totalAmount' => 500123,
            'status' => PaymentStatus::Captured
        ]);

        PaymentFactory::assert()
            ->count(1);

        self::assertTrue(
            $this
                ->em
                ->getRepository(Payment::class)
                ->getTotalPaidForInvoice($invoice)
                ->isEqualTo(500123)
        );
    }

    public function testGetTotalPaidForInvoiceWithNoCapturedPayments(): void
    {
        $client = ClientFactory::createOne();
        $invoice = InvoiceFactory::createOne(['client' => $client]);
        PaymentFactory::createOne([
            'invoice' => $invoice,
            'client' => $client,
            'totalAmount' => 500123,
            'status' => PaymentStatus::Authorized
        ]);

        PaymentFactory::assert()
            ->count(1);

        self::assertTrue(
            $this
                ->em
                ->getRepository(Payment::class)
                ->getTotalPaidForInvoice($invoice)
                ->isEqualTo(0)
        );
    }

    public function testGetTotalPaidForInvoiceWithDifferentInvoice(): void
    {
        $client = ClientFactory::createOne();
        $invoice = InvoiceFactory::createMany(2, ['client' => $client]);
        PaymentFactory::createOne([
            'invoice' => $invoice[0],
            'client' => $client,
            'totalAmount' => 500123,
            'status' => PaymentStatus::Captured
        ]);

        PaymentFactory::assert()
            ->count(1);

        self::assertTrue(
            $this
                ->em
                ->getRepository(Payment::class)
                ->getTotalPaidForInvoice($invoice[1])
                ->isEqualTo(0)
        );
    }

    public function testGetTotalIncomeForClient(): void
    {
        $client = ClientFactory::createOne(['currencyCode' => 'USD']);

        PaymentFactory::createOne([
            'invoice' => InvoiceFactory::new(['client' => $client]),
            'client' => $client,
            'currencyCode' => 'USD',
            'totalAmount' => 500123,
            'status' => PaymentStatus::Captured
        ]);

        PaymentFactory::assert()
            ->count(1);

        self::assertTrue(
            $this
                ->em
                ->getRepository(Payment::class)
                ->getTotalIncomeForClient($client)
                ->isEqualTo(500123)
        );
    }

    public function testGetTotalIncomeForClientWithNoPayments(): void
    {
        $client = ClientFactory::createOne(['currencyCode' => 'USD']);

        PaymentFactory::createOne([
            'invoice' => InvoiceFactory::new(['client' => $client]),
            'client' => ClientFactory::createOne(['currencyCode' => 'USD']),
            'currencyCode' => 'USD',
            'totalAmount' => 500123,
            'status' => PaymentStatus::Captured
        ]);

        PaymentFactory::assert()
            ->count(1);

        self::assertTrue(
            $this
                ->em
                ->getRepository(Payment::class)
                ->getTotalIncomeForClient($client)
                ->isZero()
        );
    }

    public function testGetGridQuery(): void
    {
        $queryBuilder = $this
            ->em
            ->getRepository(Payment::class)
            ->getGridQuery();

        self::assertSame(
            'SELECT p, c, i, m FROM ' . Payment::class . ' p INNER JOIN p.client c INNER JOIN p.invoice i INNER JOIN p.method m',
            $queryBuilder->getDQL()
        );

        $client = new Client();

        $queryBuilder = $this
            ->em
            ->getRepository(Payment::class)
            ->getGridQuery(['client' => $client]);

        self::assertSame(
            'SELECT p, c, i, m FROM ' . Payment::class . ' p INNER JOIN p.client c INNER JOIN p.invoice i INNER JOIN p.method m WHERE p.client = :client',
            $queryBuilder->getDQL()
        );

        self::assertSame(
            $client,
            $queryBuilder->getParameter('client')
                ->getValue()
        );

        $invoice = new Invoice();

        $queryBuilder = $this
            ->em
            ->getRepository(Payment::class)
            ->getGridQuery(['invoice' => $invoice]);

        self::assertSame(
            'SELECT p, c, i, m FROM ' . Payment::class . ' p INNER JOIN p.client c INNER JOIN p.invoice i INNER JOIN p.method m WHERE p.invoice = :invoice',
            $queryBuilder->getDQL()
        );

        self::assertSame(
            $invoice,
            $queryBuilder->getParameter('invoice')
                ->getValue()
        );

        $invoice = new Invoice();
        $client = new Client();

        $queryBuilder = $this
            ->em
            ->getRepository(Payment::class)
            ->getGridQuery(['client' => $client, 'invoice' => $invoice]);

        self::assertSame(
            'SELECT p, c, i, m FROM ' . Payment::class . ' p INNER JOIN p.client c INNER JOIN p.invoice i INNER JOIN p.method m WHERE p.invoice = :invoice AND p.client = :client',
            $queryBuilder->getDQL()
        );

        self::assertSame(
            $client,
            $queryBuilder->getParameter('client')
                ->getValue()
        );

        self::assertSame(
            $invoice,
            $queryBuilder->getParameter('invoice')
                ->getValue()
        );
    }

    public function testGetPaymentsForClient(): void
    {
        $client = ClientFactory::createOne(['currencyCode' => 'USD']);

        $created = DateTime::createFromFormat('Y-m-d', Carbon::now()->format('Y-m-d'));
        $completed = DateTime::createFromFormat('Y-m-d', Carbon::now()->format('Y-m-d'));

        $invoice = InvoiceFactory::createOne(['client' => $client, 'invoiceId' => 'INV-FOO']);
        $payment = PaymentFactory::createOne([
            'invoice' => $invoice,
            'client' => $client,
            'currencyCode' => 'USD',
            'totalAmount' => 500123,
            'status' => PaymentStatus::Captured,
            'message' => 'test',
            'created' => $created,
            'completed' => $completed,
            'method' => PaymentMethodFactory::new(['name' => 'test-payment']),
        ]);

        self::assertEquals(
            [
                [
                    'id' => $payment->getId(),
                    'totalAmount' => 500123,
                    'currencyCode' => 'USD',
                    'created' => $created,
                    'completed' => $completed,
                    'status' => PaymentStatus::Captured,
                    'invoice' => 'INV-FOO',
                    'method' => 'test-payment',
                    'message' => 'test',
                    'invoice_ulid' => $payment->getInvoice()
                        ->getId(),
                ]
            ],
            $this
                ->em
                ->getRepository(Payment::class)
                ->getPaymentsForClient($client)
        );
    }

    /**
     * @throws MathException
     */
    public function testGetTotalIncome(): void
    {
        $client = ClientFactory::createOne(['currencyCode' => 'USD']);

        PaymentFactory::createMany(3, [
            'invoice' => InvoiceFactory::new(['client' => $client]),
            'client' => $client,
            'currencyCode' => 'USD',
            'totalAmount' => 500123,
            'status' => PaymentStatus::Captured
        ]);

        PaymentFactory::createMany(2, [
            'invoice' => InvoiceFactory::new(['client' => $client]),
            'client' => ClientFactory::createOne(['currencyCode' => 'EUR']),
            'currencyCode' => 'EUR',
            'totalAmount' => 500123,
            'status' => PaymentStatus::Captured
        ]);

        PaymentFactory::assert()
            ->count(5);

        self::assertEquals(
            [
                'USD' => BigInteger::of(500123 * 3),
                'EUR' => BigInteger::of(500123 * 2),
            ],
            $this
                ->em
                ->getRepository(Payment::class)
                ->getTotalIncome()
        );
    }

    /**
     * @throws MathException
     */
    public function testGetTotalIncomeWithMultipleCurrencies(): void
    {
        $client = ClientFactory::createOne(['currencyCode' => 'USD']);

        PaymentFactory::createMany(3, [
            'invoice' => InvoiceFactory::new(['client' => $client]),
            'client' => $client,
            'currencyCode' => 'USD',
            'totalAmount' => 500123,
            'status' => PaymentStatus::Captured
        ]);

        $client = ClientFactory::createOne(['currencyCode' => 'EUR']);

        PaymentFactory::createOne([
            'invoice' => InvoiceFactory::new(['client' => $client]),
            'client' => $client,
            'currencyCode' => 'EUR',
            'totalAmount' => 500123,
            'status' => PaymentStatus::Captured
        ]);

        PaymentFactory::assert()
            ->count(4);

        self::assertEquals(
            [
                'USD' => BigInteger::of(500123 * 3),
                'EUR' => BigInteger::of(500123),
            ],
            $this
                ->em
                ->getRepository(Payment::class)
                ->getTotalIncome()
        );
    }

    public function testGetPaymentsForInvoice(): void
    {
        $client = ClientFactory::createOne(['currencyCode' => 'USD']);

        $invoice = InvoiceFactory::new(['client' => $client, 'invoiceId' => 'INV-FOO'])
            ->create();

        $created = DateTime::createFromFormat('Y-m-d', Carbon::now()->format('Y-m-d'));
        $completed = DateTime::createFromFormat('Y-m-d', Carbon::now()->format('Y-m-d'));

        $payment = PaymentFactory::createOne([
            'invoice' => $invoice,
            'client' => $client,
            'currencyCode' => 'USD',
            'totalAmount' => 500123,
            'status' => PaymentStatus::Captured,
            'message' => 'test',
            'created' => $created,
            'completed' => $completed,
            'method' => PaymentMethodFactory::createOne(['name' => 'test-payment']),
        ]);

        self::assertEquals(
            [
                [
                    'id' => $payment->getId(),
                    'totalAmount' => 500123,
                    'currencyCode' => 'USD',
                    'created' => $created,
                    'completed' => $completed,
                    'status' => PaymentStatus::Captured,
                    'invoice' => 'INV-FOO',
                    'method' => 'test-payment',
                    'message' => 'test',
                    'invoice_ulid' => $payment->getInvoice()
                        ->getId(),
                ]
            ],
            $this
                ->em
                ->getRepository(Payment::class)
                ->getPaymentsForInvoice($invoice)
        );
    }

    public function testGetPaymentsByMonth(): void
    {
        $repository = $this->em->getRepository(Payment::class);
        $created = CarbonImmutable::now($repository->getReportingMonthStart()->getTimezone());

        PaymentFactory::createOne([
            'totalAmount' => 500123,
            'created' => $created,
        ]);

        self::assertEquals(
            [
                $created->format('F Y') => 500123,
            ],
            $this
                ->em
                ->getRepository(Payment::class)
                ->getPaymentsByMonth()
        );
    }

    public function testReportingUsesCompanyCalendarAcrossUtcYearBoundary(): void
    {
        self::getContainer()->get(SystemConfig::class)->set('system/company/timezone', 'America/Toronto');

        Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 04:30:00', 'UTC'));

        try {
            foreach ([
                ['2026-12-01 04:59:59', 100], // Nov 30 in Toronto
                ['2026-12-01 05:00:00', 200], // Dec 1, inclusive
                ['2027-01-01 04:00:00', 300], // Dec 31 in Toronto
                ['2027-01-01 05:00:00', 400], // Jan 1, exclusive this month
            ] as [$timestamp, $amount]) {
                PaymentFactory::createOne([
                    'company' => $this->company,
                    'created' => CarbonImmutable::parse($timestamp, 'UTC'),
                    'completed' => CarbonImmutable::parse($timestamp, 'UTC'),
                    'totalAmount' => $amount,
                    'status' => PaymentStatus::Captured,
                    'currencyCode' => 'CAD',
                ]);
            }
            // A payment initiated in November and captured in December belongs in December income.
            PaymentFactory::createOne([
                'company' => $this->company,
                'created' => CarbonImmutable::parse('2026-12-01 04:59:59', 'UTC'),
                'completed' => CarbonImmutable::parse('2026-12-01 05:00:00', 'UTC'),
                'totalAmount' => 50,
                'status' => PaymentStatus::Captured,
                'currencyCode' => 'CAD',
            ]);
            $this->em->clear();

            $repository = $this->em->getRepository(Payment::class);
            $monthStart = $repository->getReportingMonthStart();
            self::assertSame('2026-12-01 00:00:00 -05:00', $monthStart->format('Y-m-d H:i:s P'));
            self::assertTrue($repository->getPaymentsThisMonth()['CAD']->isEqualTo(550));

            $revenue = $repository->getRevenueByMonthGrouped(12, $monthStart);
            self::assertTrue($revenue['2026-11']['CAD']->isEqualTo(100));
            self::assertTrue($revenue['2026-12']['CAD']->isEqualTo(550));
            self::assertArrayNotHasKey('2027-01', $revenue);
            self::assertSame(['November 2026' => 150, 'December 2026' => 500, 'January 2027' => 400], $repository->getPaymentsByMonth());

            $financial = self::getContainer()->get(FinancialReportService::class);
            $report = $financial->build(new DateTimeImmutable('2026-12-01'), new DateTimeImmutable('2026-12-31'));
            self::assertTrue($report['revenue']->isEqualTo(550));
            self::assertCount(3, $report['payments']);
            self::assertSame('America/Toronto', $report['timezone']->getName());
            self::assertTrue($financial->build(new DateTimeImmutable('2027-01-01'), new DateTimeImmutable('2027-01-01'))['revenue']->isEqualTo(400));

            Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 05:00:00', 'UTC'));
            self::assertTrue($repository->getPaymentsThisMonth()['CAD']->isEqualTo(400));
            self::assertTrue($repository->getRevenueByMonthGrouped()['2027-01']['CAD']->isEqualTo(400));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function testUpdatePaymentStatus(): void
    {
        /** @var Payment $payment */
        $payment = PaymentFactory::createOne([
            'status' => PaymentStatus::Pending,
        ]);

        $this
            ->em
            ->getRepository(Payment::class)
            ->updatePaymentStatus(new ArrayCollection([$payment]), PaymentStatus::Captured);

        $this->em->clear();

        $payment = $this->em->getRepository(Payment::class)->find($payment->getId());
        self::assertInstanceOf(Payment::class, $payment);

        self::assertSame(PaymentStatus::Captured, $payment->getStatus());
    }

    /**
     * @throws MathException
     */
    public function testGetRecentPayments(): void
    {
        $client = ClientFactory::createOne(['currencyCode' => 'USD']);
        $invoice = InvoiceFactory::new(['client' => $client, 'invoiceId' => 'INV-FOO'])
            ->create();

        $created = DateTime::createFromFormat('Y-m-d', Carbon::now()->format('Y-m-d'));
        $completed = DateTime::createFromFormat('Y-m-d', Carbon::now()->format('Y-m-d'));

        $payment = PaymentFactory::createOne([
            'invoice' => $invoice,
            'client' => $client,
            'currencyCode' => 'USD',
            'totalAmount' => 500123,
            'status' => PaymentStatus::Captured,
            'message' => 'test',
            'created' => $created,
            'completed' => $completed,
            'method' => PaymentMethodFactory::createOne(['name' => 'test-payment']),
        ]);

        self::assertEquals(
            [
                [
                    'id' => $payment->getId(),
                    'totalAmount' => 500123,
                    'currencyCode' => 'USD',
                    'created' => $created,
                    'completed' => $completed,
                    'status' => PaymentStatus::Captured,
                    'invoice' => 'INV-FOO',
                    'method' => 'test-payment',
                    'client_id' => $client->getId(),
                    'client' => $client->getName(),
                    'message' => 'test',
                    'amount' => BigInteger::of(500123),
                    'invoice_ulid' => $payment->getInvoice()
                        ->getId(),
                ]
            ],
            $this
                ->em
                ->getRepository(Payment::class)
                ->getRecentPayments()
        );
    }
}
