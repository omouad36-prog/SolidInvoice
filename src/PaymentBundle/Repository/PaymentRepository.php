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

namespace SolidInvoice\PaymentBundle\Repository;

use Brick\Math\BigInteger;
use Brick\Math\BigNumber;
use Brick\Math\Exception\MathException;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DateMalformedStringException;
use DateTime;
use DateTimeInterface;
use DateTimeZone;
use Deprecated;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\NonUniqueResultException;
use Doctrine\ORM\NoResultException;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\SettingsBundle\SystemConfig;
use SolidWorx\Platform\PlatformBundle\Repository\EntityRepository;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;
use function array_map;

/**
 * @extends EntityRepository<Payment>
 * @see \SolidInvoice\PaymentBundle\Tests\Repository\PaymentRepositoryTest
 */
class PaymentRepository extends EntityRepository
{
    public function __construct(ManagerRegistry $registry, private readonly SystemConfig $systemConfig)
    {
        parent::__construct($registry, Payment::class);
    }

    /**
     * Report in the selected company's calendar, not the UTC storage calendar.
     * Older workspaces without a configured timezone retain the process timezone.
     */
    public function getReportingTimezone(): DateTimeZone
    {
        $configured = $this->systemConfig->get('system/company/timezone');
        $timezone = is_string($configured) && in_array($configured, DateTimeZone::listIdentifiers(), true)
            ? $configured
            : date_default_timezone_get();

        return new DateTimeZone($timezone);
    }

    public function getReportingMonthStart(): CarbonImmutable
    {
        return CarbonImmutable::now($this->getReportingTimezone())->startOfMonth();
    }

    /**
     * Gets the total income that was received.
     *
     * @return BigInteger[]
     * @throws MathException
     */
    public function getTotalIncome(): array
    {
        $qb = $this->createQueryBuilder('p');

        $qb->select('SUM(p.totalAmount) as total', 'p.currencyCode')
            ->where('p.status = :status')
            ->groupBy('p.currencyCode')
            ->setParameter('status', PaymentStatus::Captured->value);

        $query = $qb->getQuery();

        $results = [];

        foreach ($query->getArrayResult() as $result) {
            if (null !== $result['currencyCode'] && '' !== $result['currencyCode'] && null !== $result['total']) {
                $results[$result['currencyCode']] = BigInteger::of($result['total']);
            }
        }

        return $results;
    }

    /**
     * Returns an array of all the payments for an invoice.
     *
     * @return array<string, string|int|DateTimeInterface>
     */
    public function getPaymentsForInvoice(Invoice $invoice, ?string $orderField = null, string $sort = 'DESC'): array
    {
        $queryBuilder = $this->getPaymentQueryBuilder($orderField, $sort);

        $queryBuilder
            ->where('p.invoice = :invoice')
            ->setParameter('invoice', $invoice->getId(), UlidType::NAME);

        return $queryBuilder->getQuery()->getArrayResult();
    }

    protected function getPaymentQueryBuilder(?string $orderField = null, string $sort = 'DESC'): QueryBuilder
    {
        $orderField ??= 'p.created';

        $queryBuilder = $this->createQueryBuilder('p');

        $queryBuilder->select(
            [
                'p.id',
                'p.totalAmount',
                'p.currencyCode',
                'p.created',
                'p.completed',
                'p.status',
                'i.id as invoice_ulid',
                'i.invoiceId as invoice',
                'm.name as method',
                'p.message',
            ]
        )
            ->join('p.method', 'm')
            ->join('p.invoice', 'i')
            ->orderBy($orderField, $sort);

        return $queryBuilder;
    }

    /**
     * Returns an array of all the payments for an invoice.
     */
    public function getTotalPaidForInvoice(Invoice $invoice): BigNumber
    {
        if (! $invoice->getId() instanceof Ulid) {
            return BigInteger::zero();
        }

        $queryBuilder = $this->createQueryBuilder('p');

        $queryBuilder
            ->select('SUM(p.totalAmount) as total')
            ->where('p.invoice = :invoice')
            ->andWhere('p.status = :status')
            ->setParameter('invoice', $invoice->getId(), UlidType::NAME)
            ->setParameter('status', PaymentStatus::Captured->value);

        $query = $queryBuilder->getQuery();

        try {
            return BigNumber::of((int) $query->getSingleScalarResult());
        } catch (NoResultException | NonUniqueResultException | MathException) {
            return BigInteger::zero();
        }
    }

    /**
     * Returns an array of all the payments for a client.
     *
     * @return array<string, string|int|DateTimeInterface>
     */
    public function getPaymentsForClient(Client $client, ?string $orderField = null, string $sort = 'DESC'): array
    {
        $queryBuilder = $this->getPaymentQueryBuilder($orderField, $sort);

        $queryBuilder
            ->where('p.client = :client')
            ->setParameter('client', $client->getId(), UlidType::NAME);

        return $queryBuilder->getQuery()->getArrayResult();
    }

    /**
     * Gets the most recent created payments.
     *
     * @return array<string, array<string|int|DateTimeInterface|BigInteger>>
     * @throws MathException
     */
    public function getRecentPayments(int $limit = 5): array
    {
        $qb = $this->getPaymentQueryBuilder();

        $qb->addSelect(
            [
                'c.name as client',
                'c.id as client_id',
            ]
        )
            ->join('p.client', 'c')
            ->setMaxResults($limit);

        return array_map(static function (array $payment): array {
            $payment['amount'] = BigInteger::of($payment['totalAmount']);

            return $payment;
        }, $qb->getQuery()->getArrayResult());
    }

    /**
     * @return array<array<int>>
     */
    #[Deprecated(message: 'Use getPaymentsByMonth instead')]
    public function getPaymentsList(?DateTime $timestamp = null): array
    {
        $queryBuilder = $this->createQueryBuilder('p');

        $queryBuilder->select('p.totalAmount', 'p.created');

        if ($timestamp instanceof DateTime) {
            $queryBuilder->andWhere('p.created >= :date')
                ->setParameter('date', $timestamp);
        }

        $queryBuilder
            ->groupBy('p.created, p.totalAmount')
            ->orderBy('p.created', 'ASC');

        $query = $queryBuilder->getQuery();

        $payments = $this->formatDate($query);

        $results = [];

        foreach ($payments as $date => $amount) {
            $results[] = [Carbon::parse($date)->getTimestamp() * 1000, $amount];
        }

        return $results;
    }

    /**
     * @return array<string, int>
     * @param Query<mixed, mixed> $query
     */
    private function formatDate(Query $query, string $dateFormat = 'Y-m-d', ?DateTimeZone $timezone = null): array
    {
        $payments = [];
        $timezone ??= $this->getReportingMonthStart()->getTimezone();

        foreach ($query->getArrayResult() as $result) {
            /** @var DateTime $created */
            $created = $result['created'];

            $date = CarbonImmutable::instance($created)->setTimezone($timezone)->format($dateFormat);
            $payments[$date] ??= 0;

            $payments[$date] += $result['totalAmount'];
        }

        return $payments;
    }

    /**
     * @return array<string, int>
     */
    public function getPaymentsByMonth(): array
    {
        $queryBuilder = $this->createQueryBuilder('p');

        $queryBuilder->select(
            [
                'p.totalAmount',
                'p.created',
            ]
        )
            ->where('p.created >= :date')
            ->setParameter('date', CarbonImmutable::now($this->getReportingMonthStart()->getTimezone())->subYearNoOverflow(), Types::DATETIME_IMMUTABLE)
            ->orderBy('p.created', 'ASC');

        $query = $queryBuilder->getQuery();

        return $this->formatDate($query, 'F Y');
    }

    /**
     * @param Payment[]|Collection<int, Payment> $payments
     */
    public function updatePaymentStatus(iterable $payments, PaymentStatus $status): int
    {
        foreach ($payments as $payment) {
            $payment->setStatus($status);
        }

        $this->getEntityManager()->flush();

        return count($payments);
    }

    /**
     * @param array{client?: Client, invoice?: Invoice} $parameters
     */
    public function getGridQuery(array $parameters = []): QueryBuilder
    {
        $qb = $this->createQueryBuilder('p');

        $qb->select(['p', 'c', 'i', 'm'])
            ->join('p.client', 'c')
            ->join('p.invoice', 'i')
            ->join('p.method', 'm');

        if (isset($parameters['invoice'])) {
            $qb->andWhere('p.invoice = :invoice');
            $qb->setParameter('invoice', $parameters['invoice'], UlidType::NAME);
        }

        if (isset($parameters['client'])) {
            $qb->andWhere('p.client = :client');
            $qb->setParameter('client', $parameters['client'], UlidType::NAME);
        }

        return $qb;
    }

    /**
     * @throws MathException
     */
    public function getTotalIncomeForClient(Client $client): BigInteger
    {
        $qb = $this->createQueryBuilder('p');

        $qb->select('SUM(p.totalAmount) as total', 'p.currencyCode')
            ->where('p.status = :status')
            ->andWhere('p.client = :client')
            ->groupBy('p.currencyCode')
            ->setParameter('client', $client->getId(), UlidType::NAME)
            ->setParameter('status', PaymentStatus::Captured->value);

        $query = $qb->getQuery();

        $result = $query->getResult();

        if ([] === $result) {
            return BigInteger::zero();
        }

        return BigInteger::of($result[0]['total']);
    }

    /**
     * Get revenue grouped by month and currency for dashboard chart.
     *
     * @return array<string, array<non-empty-string, BigInteger>>
     * @throws DateMalformedStringException
     */
    public function getRevenueByMonthGrouped(int $months = 12, ?CarbonImmutable $monthStart = null): array
    {
        $monthStart ??= $this->getReportingMonthStart();
        $qb = $this->createQueryBuilder('p');

        $qb->select('p.totalAmount', 'p.created', 'p.completed', 'p.currencyCode')
            ->where('COALESCE(p.completed, p.created) >= :date')
            ->andWhere('p.status = :status')
            ->andWhere('COALESCE(p.completed, p.created) < :end')
            ->setParameter('date', $monthStart->subMonthsNoOverflow($months - 1), Types::DATETIME_IMMUTABLE)
            ->setParameter('end', $monthStart->addMonthNoOverflow(), Types::DATETIME_IMMUTABLE)
            ->setParameter('status', PaymentStatus::Captured->value)
            ->orderBy('p.created', 'ASC');

        /** @var array<string, array<non-empty-string, BigInteger>> $results */
        $results = [];

        foreach ($qb->getQuery()->getArrayResult() as $result) {
            $currency = $result['currencyCode'];

            // Matches getTotalIncome() and getPaymentsThisMonth(): a payment without a currency
            // cannot be attributed to a currency series, and a null code would otherwise land
            // under the '' array key.
            if (null === $currency || '' === $currency) {
                continue;
            }

            /** @var DateTimeInterface $received */
            $received = $result['completed'] ?? $result['created'];
            $month = CarbonImmutable::instance($received)->setTimezone($monthStart->getTimezone())->format('Y-m');

            $results[$month] ??= [];

            $results[$month][$currency] ??= BigInteger::zero();

            $results[$month][$currency] = $results[$month][$currency]->plus(BigNumber::of($result['totalAmount']));
        }

        return $results;
    }

    /**
     * Get total payments received in the current month grouped by currency.
     *
     * @return array<string, BigInteger>
     * @throws MathException
     */
    public function getPaymentsThisMonth(): array
    {
        $startOfMonth = $this->getReportingMonthStart();
        $endOfMonth = $startOfMonth->addMonthNoOverflow();

        $qb = $this->createQueryBuilder('p');

        $qb->select('SUM(p.totalAmount) as total', 'p.currencyCode')
            ->where('p.status = :status')
            ->andWhere('COALESCE(p.completed, p.created) >= :start')
            ->andWhere('COALESCE(p.completed, p.created) < :end')
            ->groupBy('p.currencyCode')
            ->setParameter('status', PaymentStatus::Captured->value)
            ->setParameter('start', $startOfMonth, Types::DATETIME_IMMUTABLE)
            ->setParameter('end', $endOfMonth, Types::DATETIME_IMMUTABLE);

        $results = [];
        foreach ($qb->getQuery()->getArrayResult() as $result) {
            if (null !== $result['currencyCode'] && '' !== $result['currencyCode'] && null !== $result['total']) {
                $results[$result['currencyCode']] = BigInteger::of($result['total']);
            }
        }

        return $results;
    }
}
