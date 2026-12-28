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

namespace SolidInvoice\CoreBundle\Action\Product;

use DateTimeImmutable;
use SolidInvoice\CoreBundle\Repository\ProductRepository;
use SolidInvoice\CoreBundle\Service\ProductCsvService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;

final class ExportCsv extends AbstractController
{
    public function __construct(
        private readonly ProductRepository $productRepository,
        private readonly ProductCsvService $csvService,
    ) {
    }

    public function __invoke(): Response
    {
        $csv = $this->csvService->exportCsv($this->productRepository->findAllOrdered());
        $filename = sprintf('products-%s.csv', (new DateTimeImmutable('now'))->format('Y-m-d'));

        return new Response($csv, Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
        ]);
    }
}
