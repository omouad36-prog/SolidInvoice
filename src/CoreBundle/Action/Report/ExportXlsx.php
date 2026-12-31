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

namespace SolidInvoice\CoreBundle\Action\Report;

use Brick\Math\BigInteger;
use DateTimeImmutable;
use SolidInvoice\CoreBundle\Service\FinancialReportService;
use SolidInvoice\CoreBundle\Service\SimpleXlsxWriter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ExportXlsx extends AbstractController
{
    public function __construct(
        private readonly FinancialReportService $reportService,
        private readonly SimpleXlsxWriter $xlsxWriter,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $fromRaw = trim((string) $request->query->get('from', ''));
        $toRaw = trim((string) $request->query->get('to', ''));
        $from = $fromRaw !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $fromRaw) ?: null : null;
        $to = $toRaw !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $toRaw) ?: null : null;

        $report = $this->reportService->build($from, $to);
        $currency = $report['currency']->getCode();

        $summaryRows = [
            [
                $this->translator->trans('report.export.label'),
                $this->translator->trans('report.export.amount'),
                $this->translator->trans('report.export.currency'),
            ],
            [$this->translator->trans('report.metric.revenue'), FinancialReportService::centsToFloat($report['revenue']), $currency],
            [$this->translator->trans('report.metric.invoiced'), FinancialReportService::centsToFloat($report['invoiced']), $currency],
            [$this->translator->trans('report.metric.outstanding'), FinancialReportService::centsToFloat($report['outstanding']), $currency],
            [$this->translator->trans('report.metric.tax_collected'), FinancialReportService::centsToFloat($report['tax_collected']), $currency],
            [$this->translator->trans('report.metric.expenses'), FinancialReportService::centsToFloat($report['expenses_total']), $currency],
            [$this->translator->trans('report.metric.expenses_tax'), FinancialReportService::centsToFloat($report['expenses_tax']), $currency],
            [$this->translator->trans('report.metric.net_profit'), FinancialReportService::centsToFloat($report['net_profit']), $currency],
        ];

        $paymentRows = [
            [
                $this->translator->trans('expense.form.date'),
                $this->translator->trans('report.export.invoice'),
                $this->translator->trans('report.export.client'),
                $this->translator->trans('expense.form.payment_method'),
                $this->translator->trans('report.export.amount'),
                $this->translator->trans('report.export.currency'),
            ],
        ];
        foreach ($report['payments'] as $payment) {
            $pDate = $payment->getCompleted() ?? $payment->getCreated();
            $paymentRows[] = [
                $pDate ? $pDate->setTimezone($report['timezone'])->format('Y-m-d') : '',
                $payment->getInvoice()?->getInvoiceId() ?? '',
                $payment->getClient()?->getName() ?? '',
                $payment->getMethod()?->getName() ?? '',
                FinancialReportService::centsToFloat(BigInteger::of($payment->getTotalAmount() ?? 0)),
                $currency,
            ];
        }

        $invoiceRows = [
            [
                $this->translator->trans('expense.form.date'),
                $this->translator->trans('report.export.invoice'),
                $this->translator->trans('report.export.client'),
                $this->translator->trans('product.index.status'),
                $this->translator->trans('report.metric.tax_collected'),
                $this->translator->trans('report.export.amount'),
                $this->translator->trans('report.metric.outstanding'),
            ],
        ];
        foreach ($report['invoices'] as $invoice) {
            $invoiceRows[] = [
                $invoice->getInvoiceDate()->format('Y-m-d'),
                $invoice->getInvoiceId(),
                $invoice->getClient()->getName(),
                $invoice->getStatus()?->value ?? '',
                FinancialReportService::centsToFloat($invoice->getTax()->toBigInteger()),
                FinancialReportService::centsToFloat($invoice->getTotal()->toBigInteger()),
                FinancialReportService::centsToFloat($invoice->getBalance()->toBigInteger()),
            ];
        }

        $expenseRows = [
            [
                $this->translator->trans('expense.form.date'),
                $this->translator->trans('expense.form.description'),
                $this->translator->trans('expense.form.vendor'),
                $this->translator->trans('expense.form.category'),
                $this->translator->trans('expense.form.payment_method'),
                $this->translator->trans('expense.form.tax_amount'),
                $this->translator->trans('expense.form.amount'),
            ],
        ];
        foreach ($report['expenses'] as $expense) {
            $expenseRows[] = [
                $expense->getExpenseDate()->format('Y-m-d'),
                $expense->getDescription(),
                $expense->getVendor() ?? '',
                $this->translator->trans($expense->getCategoryLabelKey()),
                $this->translator->trans('expense.payment_method.' . $expense->getPaymentMethod()),
                $expense->getTaxAmount() !== null ? FinancialReportService::centsToFloat($expense->getTaxAmount()->toBigInteger()) : 0.0,
                FinancialReportService::centsToFloat($expense->getAmount()->toBigInteger()),
            ];
        }

        $xlsx = $this->xlsxWriter->generate([
            $this->translator->trans('report.section.summary') => $summaryRows,
            $this->translator->trans('report.section.payments') => $paymentRows,
            $this->translator->trans('report.section.invoices') => $invoiceRows,
            $this->translator->trans('report.section.expenses') => $expenseRows,
        ]);

        return new Response($xlsx, Response::HTTP_OK, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => sprintf('attachment; filename="financial-report-%s.xlsx"', date('Y-m-d')),
        ]);
    }
}
