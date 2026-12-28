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

namespace SolidInvoice\CoreBundle\Service;

use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use DateTimeImmutable;
use Money\Currency;
use SolidInvoice\CoreBundle\Entity\Expense;
use SolidInvoice\CoreBundle\Enum\ExpenseCategory;
use SolidInvoice\CoreBundle\Repository\ExpenseRepository;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\InvoiceBundle\Repository\InvoiceRepository;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Repository\PaymentRepository;
use SolidInvoice\SettingsBundle\SystemConfig;
use Throwable;
use function arsort;
use function round;

final class FinancialReportService
{
    public function __construct(
        private readonly InvoiceRepository $invoiceRepository,
        private readonly PaymentRepository $paymentRepository,
        private readonly ExpenseRepository $expenseRepository,
        private readonly SystemConfig $systemConfig,
    ) {
    }

    /**
     * Builds a company-isolated financial report for the given optional date range.
     *
     * @return array{
     *     from: ?DateTimeImmutable,
     *     to: ?DateTimeImmutable,
     *     currency: Currency,
     *     revenue: BigInteger,
     *     invoiced: BigInteger,
     *     outstanding: BigInteger,
     *     tax_collected: BigInteger,
     *     expenses_total: BigInteger,
     *     expenses_tax: BigInteger,
     *     net_profit: BigInteger,
     *     profit_margin: ?float,
     *     invoices: list<Invoice>,
     *     payments: list<Payment>,
     *     expenses: list<Expense>,
     *     expenses_by_category: array<string, BigInteger>
     * }
     */
    public function build(?DateTimeImmutable $from = null, ?DateTimeImmutable $to = null): array
    {
        $fromStart = $from?->setTime(0, 0, 0);
        $toEnd = $to?->setTime(23, 59, 59);

        $invoiceQb = $this->invoiceRepository->createQueryBuilder('i')
            ->andWhere('i.status NOT IN (:excludedStatuses)')
            ->setParameter('excludedStatuses', [InvoiceStatus::Draft->value, InvoiceStatus::Cancelled->value])
            ->orderBy('i.invoiceDate', 'DESC');

        if ($fromStart instanceof DateTimeImmutable) {
            $invoiceQb->andWhere('i.invoiceDate >= :from')->setParameter('from', $fromStart);
        }
        if ($toEnd instanceof DateTimeImmutable) {
            $invoiceQb->andWhere('i.invoiceDate <= :to')->setParameter('to', $toEnd);
        }

        /** @var list<Invoice> $invoices */
        $invoices = $invoiceQb->getQuery()->getResult();

        $invoiced = BigInteger::zero();
        $outstanding = BigInteger::zero();
        $taxCollected = BigInteger::zero();
        foreach ($invoices as $invoice) {
            $invoiced = $invoiced->plus($invoice->getTotal()->toBigInteger());
            $outstanding = $outstanding->plus($invoice->getBalance()->toBigInteger());
            $taxCollected = $taxCollected->plus($invoice->getTax()->toBigInteger());
        }

        $paymentQb = $this->paymentRepository->createQueryBuilder('p')
            ->andWhere('p.status = :captured')
            ->setParameter('captured', PaymentStatus::Captured->value)
            ->orderBy('p.completed', 'DESC')
            ->addOrderBy('p.created', 'DESC');

        if ($fromStart instanceof DateTimeImmutable) {
            $paymentQb->andWhere('COALESCE(p.completed, p.created) >= :from')->setParameter('from', $fromStart);
        }
        if ($toEnd instanceof DateTimeImmutable) {
            $paymentQb->andWhere('COALESCE(p.completed, p.created) <= :to')->setParameter('to', $toEnd);
        }

        /** @var list<Payment> $payments */
        $payments = $paymentQb->getQuery()->getResult();

        $revenue = BigInteger::zero();
        foreach ($payments as $payment) {
            $revenue = $revenue->plus(BigInteger::of($payment->getTotalAmount() ?? 0));
        }

        $expenses = $this->expenseRepository->findAllOrdered($from, $to);
        $expensesTotal = BigInteger::zero();
        $expensesTax = BigInteger::zero();
        $categoryTotalsCents = [];

        foreach ($expenses as $expense) {
            $amount = $expense->getAmount()->toBigInteger();
            $expensesTotal = $expensesTotal->plus($amount);
            if ($expense->getTaxAmount() !== null) {
                $expensesTax = $expensesTax->plus($expense->getTaxAmount()->toBigInteger());
            }

            $cat = $expense->getCategory();
            $categoryTotalsCents[$cat] = ($categoryTotalsCents[$cat] ?? 0) + $amount->toInt();
        }

        arsort($categoryTotalsCents);
        $expensesByCategory = [];
        foreach ($categoryTotalsCents as $cat => $cents) {
            $labelKey = ExpenseCategory::tryFrom($cat)?->labelKey() ?? ExpenseCategory::Other->labelKey();
            $expensesByCategory[$labelKey] = BigInteger::of($cents);
        }

        $netProfit = $revenue->minus($expensesTotal);
        $profitMargin = $revenue->isZero()
            ? null
            : round(($netProfit->toFloat() / $revenue->toFloat()) * 100, 1);

        try {
            $currency = $this->systemConfig->getCurrency();
        } catch (Throwable) {
            $currency = new Currency('CAD');
        }

        return [
            'from' => $from,
            'to' => $to,
            'currency' => $currency,
            'revenue' => $revenue,
            'invoiced' => $invoiced,
            'outstanding' => $outstanding,
            'tax_collected' => $taxCollected,
            'expenses_total' => $expensesTotal,
            'expenses_tax' => $expensesTax,
            'net_profit' => $netProfit,
            'profit_margin' => $profitMargin,
            'invoices' => $invoices,
            'payments' => $payments,
            'expenses' => $expenses,
            'expenses_by_category' => $expensesByCategory,
        ];
    }

    public static function centsToFloat(BigInteger $cents): float
    {
        return (float) $cents->toBigDecimal()->dividedBy(100, 2, RoundingMode::HalfUp)->__toString();
    }

    public static function centsToDecimalString(BigInteger $cents): string
    {
        return $cents->toBigDecimal()->dividedBy(100, 2, RoundingMode::HalfUp)->__toString();
    }
}
