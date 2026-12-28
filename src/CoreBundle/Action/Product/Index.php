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

use SolidInvoice\CoreBundle\Entity\Product;
use SolidInvoice\CoreBundle\Repository\ProductRepository;
use SolidInvoice\SettingsBundle\SystemConfig;
use Symfony\Bridge\Twig\Attribute\Template;
use Symfony\Component\HttpFoundation\Request;

final readonly class Index
{
    public function __construct(
        private ProductRepository $productRepository,
        private SystemConfig $systemConfig,
    ) {
    }

    /**
     * @return array{products: list<Product>, currency: \Money\Currency}
     */
    #[Template('@SolidInvoiceCore/Product/index.html.twig')]
    public function __invoke(Request $request): array
    {
        return [
            'products' => $this->productRepository->findAllOrdered(),
            'currency' => $this->systemConfig->getCurrency(),
        ];
    }
}
