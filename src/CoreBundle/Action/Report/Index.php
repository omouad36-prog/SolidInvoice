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
use SolidInvoice\CoreBundle\Service\FinancialReportService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class Index extends AbstractController
{
    public function __construct(
        private readonly FinancialReportService $reportService,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $fromRaw = trim((string) $request->query->get('from', ''));
        $toRaw = trim((string) $request->query->get('to', ''));

        $from = $fromRaw !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $fromRaw) ?: null : null;
        $to = $toRaw !== '' ? DateTimeImmutable::createFromFormat('!Y-m-d', $toRaw) ?: null : null;

        $report = $this->reportService->build($from, $to);

        return $this->render('@SolidInvoiceCore/Report/index.html.twig', [
            'report' => $report,
            'filter_from' => $fromRaw,
            'filter_to' => $toRaw,
        ]);
    }
}
