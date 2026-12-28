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
use SolidInvoice\CoreBundle\Repository\ProductRepository;
use SolidInvoice\CoreBundle\Service\ProductImageStorage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Ulid;

final class Delete extends AbstractController
{
    public function __construct(
        private readonly ProductRepository $productRepository,
        private readonly ProductImageStorage $imageStorage,
        private readonly CompanySelector $companySelector,
    ) {
    }

    public function __invoke(Request $request, Product $product): RedirectResponse
    {
        if ($this->isCsrfTokenValid('delete_product_' . $product->getId(), (string) $request->request->get('_token'))) {
            $companyId = $this->companySelector->getCompany();
            if ($companyId instanceof Ulid) {
                $this->imageStorage->delete($product->getImagePath(), $companyId);
            }

            $this->productRepository->delete($product);
            $this->addFlash('success', 'product.flash.deleted');
        }

        return $this->redirectToRoute('_products_index');
    }
}
