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

namespace SolidInvoice\CoreBundle\Action\Expense;

use Brick\Math\BigInteger;
use DateTimeImmutable;
use Money\Currency;
use SolidInvoice\CoreBundle\Enum\ExpenseCategory;
use SolidInvoice\CoreBundle\Repository\ExpenseRepository;
use SolidInvoice\SettingsBundle\SystemConfig;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class Index extends AbstractController
{
    public function __construct(
        private readonly ExpenseRepository $expenseRepository,
        private readonly SystemConfig $systemConfig,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $fromRaw = trim((string) $request->query->get('from', ''));
        $toRaw = trim((string) $request->query->get('to', ''));
        $category = trim((string) $request->query->get('category', ''));

        $from = $fromRaw !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $fromRaw) ?: null : null;
        $to = $toRaw !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $toRaw) ?: null : null;

        $expenses = $this->expenseRepository->findAllOrdered($from, $to, $category !== '' ? $category : null);

        $totalAmount = BigInteger::zero();
        $totalTax = BigInteger::zero();
        foreach ($expenses as $expense) {
            $totalAmount = $totalAmount->plus($expense->getAmount()->toBigInteger());
            if ($expense->getTaxAmount() !== null) {
                $totalTax = $totalTax->plus($expense->getTaxAmount()->toBigInteger());
            }
        }

        try {
            $currency = $this->systemConfig->getCurrency();
        } catch (Throwable) {
            $currency = new Currency('CAD');
        }

        return $this->render('@SolidInvoiceCore/Expense/index.html.twig', [
            'expenses' => $expenses,
            'total_amount' => $totalAmount,
            'total_tax' => $totalTax,
            'currency' => $currency,
            'categories' => ExpenseCategory::cases(),
            'filter_from' => $fromRaw,
            'filter_to' => $toRaw,
            'filter_category' => $category,
        ]);
    }
}
