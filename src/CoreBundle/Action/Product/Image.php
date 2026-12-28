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

use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Product;
use SolidInvoice\CoreBundle\Service\ProductImageStorage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Ulid;

final class Image extends AbstractController
{
    public function __construct(
        private readonly ProductImageStorage $imageStorage,
        private readonly CompanySelector $companySelector,
    ) {
    }

    public function __invoke(Product $product): Response
    {
        $companyId = $this->companySelector->getCompany();
        if (! $companyId instanceof Ulid || ! $product->getCompany()->getId()->equals($companyId)) {
            throw new NotFoundHttpException();
        }

        $path = $this->imageStorage->resolveForProduct($product, $companyId);
        if ($path === null) {
            throw new NotFoundHttpException();
        }

        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', $this->imageStorage->contentTypeForPath($path));
        $response->headers->set('Cache-Control', 'private, max-age=3600');

        return $response;
    }
}
