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

use SolidInvoice\CoreBundle\Service\ProductCsvService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;
use function count;
use function file_get_contents;

final class ImportCsv extends AbstractController
{
    public function __construct(
        private readonly ProductCsvService $csvService,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function __invoke(Request $request): RedirectResponse
    {
        if (! $this->isCsrfTokenValid('products_import_csv', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'product.import.invalid_csrf');

            return $this->redirectToRoute('_products_index');
        }

        $file = $request->files->get('csv_file');
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            $this->addFlash('danger', 'product.import.missing_file');

            return $this->redirectToRoute('_products_index');
        }

        if ($file->getSize() > 5_242_880) {
            $this->addFlash('danger', 'product.import.too_large');

            return $this->redirectToRoute('_products_index');
        }

        $content = file_get_contents($file->getPathname());
        if ($content === false) {
            $this->addFlash('danger', 'product.import.missing_file');

            return $this->redirectToRoute('_products_index');
        }

        $result = $this->csvService->importCsv($content);

        if ($result['imported'] > 0 || $result['skipped_duplicates'] > 0) {
            $this->addFlash('success', $this->translator->trans('product.import.summary', [
                '%imported%' => $result['imported'],
                '%skipped%' => $result['skipped_duplicates'],
            ]));
        }

        if (count($result['errors']) > 0) {
            $this->addFlash('warning', implode(' | ', array_slice($result['errors'], 0, 5)));
        }

        return $this->redirectToRoute('_products_index');
    }
}
