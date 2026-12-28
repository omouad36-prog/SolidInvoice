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

use DateTimeImmutable;
use Mpdf\MpdfException;
use SolidInvoice\CoreBundle\Pdf\Generator;
use SolidInvoice\CoreBundle\Response\PdfResponse;
use SolidInvoice\CoreBundle\Service\FinancialReportService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Twig\Environment;

final class ExportPdf extends AbstractController
{
    public function __construct(
        private readonly FinancialReportService $reportService,
        private readonly Generator $pdfGenerator,
        private readonly Environment $twig,
    ) {
    }

    /**
     * @throws MpdfException
     */
    public function __invoke(Request $request): PdfResponse
    {
        if (! $this->pdfGenerator->canPrintPdf()) {
            throw new NotFoundHttpException('PDF generation is unavailable.');
        }

        $fromRaw = trim((string) $request->query->get('from', ''));
        $toRaw = trim((string) $request->query->get('to', ''));
        $from = $fromRaw !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $fromRaw) ?: null : null;
        $to = $toRaw !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $toRaw) ?: null : null;

        $report = $this->reportService->build($from, $to);
        $html = $this->twig->render('@SolidInvoiceCore/Report/pdf.html.twig', [
            'report' => $report,
            'generated_at' => new DateTimeImmutable(),
        ]);

        return new PdfResponse(
            $this->pdfGenerator->generate($html),
            sprintf('financial-report-%s.pdf', date('Y-m-d')),
        );
    }
}
