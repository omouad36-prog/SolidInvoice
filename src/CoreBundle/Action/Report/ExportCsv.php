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
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;
use function fclose;
use function fopen;
use function fputcsv;
use function rewind;
use function str_starts_with;
use function stream_get_contents;

final class ExportCsv extends AbstractController
{
    public function __construct(
        private readonly FinancialReportService $reportService,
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

        $handle = fopen('php://temp', 'r+');
        assert($handle !== false);
        fwrite($handle, "\xEF\xBB\xBF");

        $writeRow = static function (array $row) use ($handle): void {
            $safe = [];
            foreach ($row as $cell) {
                $str = (string) $cell;
                if ($str !== '' && (str_starts_with($str, '=') || str_starts_with($str, '+') || str_starts_with($str, '@'))) {
                    $str = "'" . $str;
                }
                $safe[] = $str;
            }
            fputcsv($handle, $safe, ',', '"', '');
        };

        $writeRow([$this->translator->trans('report.export.section'), $this->translator->trans('report.export.label'), $this->translator->trans('report.export.amount'), $this->translator->trans('report.export.currency')]);
        $writeRow([$this->translator->trans('report.section.summary'), $this->translator->trans('report.metric.revenue'), FinancialReportService::centsToDecimalString($report['revenue']), $currency]);
        $writeRow([$this->translator->trans('report.section.summary'), $this->translator->trans('report.metric.invoiced'), FinancialReportService::centsToDecimalString($report['invoiced']), $currency]);
        $writeRow([$this->translator->trans('report.section.summary'), $this->translator->trans('report.metric.outstanding'), FinancialReportService::centsToDecimalString($report['outstanding']), $currency]);
        $writeRow([$this->translator->trans('report.section.summary'), $this->translator->trans('report.metric.tax_collected'), FinancialReportService::centsToDecimalString($report['tax_collected']), $currency]);
        $writeRow([$this->translator->trans('report.section.summary'), $this->translator->trans('report.metric.expenses'), FinancialReportService::centsToDecimalString($report['expenses_total']), $currency]);
        $writeRow([$this->translator->trans('report.section.summary'), $this->translator->trans('report.metric.expenses_tax'), FinancialReportService::centsToDecimalString($report['expenses_tax']), $currency]);
        $writeRow([$this->translator->trans('report.section.summary'), $this->translator->trans('report.metric.net_profit'), FinancialReportService::centsToDecimalString($report['net_profit']), $currency]);

        $writeRow([]);
        $writeRow([
            $this->translator->trans('report.section.payments'),
            $this->translator->trans('expense.form.date'),
            $this->translator->trans('report.export.invoice'),
            $this->translator->trans('report.export.client'),
            $this->translator->trans('expense.form.payment_method'),
            $this->translator->trans('report.export.amount'),
        ]);
        foreach ($report['payments'] as $payment) {
            $pDate = $payment->getCompleted() ?? $payment->getCreated();
            $writeRow([
                $this->translator->trans('report.section.payments'),
                $pDate ? $pDate->setTimezone($report['timezone'])->format('Y-m-d') : '',
                $payment->getInvoice()?->getInvoiceId() ?? '',
                $payment->getClient()?->getName() ?? '',
                $payment->getMethod()?->getName() ?? '',
                FinancialReportService::centsToDecimalString(BigInteger::of($payment->getTotalAmount() ?? 0)),
            ]);
        }

        $writeRow([]);
        $writeRow([
            $this->translator->trans('report.section.expenses'),
            $this->translator->trans('expense.form.date'),
            $this->translator->trans('expense.form.description'),
            $this->translator->trans('expense.form.vendor'),
            $this->translator->trans('expense.form.category'),
            $this->translator->trans('expense.form.tax_amount'),
            $this->translator->trans('expense.form.amount'),
        ]);
        foreach ($report['expenses'] as $expense) {
            $writeRow([
                $this->translator->trans('report.section.expenses'),
                $expense->getExpenseDate()->format('Y-m-d'),
                $expense->getDescription(),
                $expense->getVendor() ?? '',
                $this->translator->trans($expense->getCategoryLabelKey()),
                $expense->getTaxAmount() !== null ? FinancialReportService::centsToDecimalString($expense->getTaxAmount()->toBigInteger()) : '',
                FinancialReportService::centsToDecimalString($expense->getAmount()->toBigInteger()),
            ]);
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return new Response($csv, Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => sprintf('attachment; filename="financial-report-%s.csv"', date('Y-m-d')),
        ]);
    }
}
