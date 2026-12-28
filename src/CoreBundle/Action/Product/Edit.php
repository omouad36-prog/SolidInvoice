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

use InvalidArgumentException;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Product;
use SolidInvoice\CoreBundle\Form\Type\ProductType;
use SolidInvoice\CoreBundle\Repository\ProductRepository;
use SolidInvoice\CoreBundle\Service\ProductImageStorage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Ulid;

final class Edit extends AbstractController
{
    public function __construct(
        private readonly ProductRepository $productRepository,
        private readonly ProductImageStorage $imageStorage,
        private readonly CompanySelector $companySelector,
    ) {
    }

    public function __invoke(Request $request, Product $product): Response
    {
        $form = $this->createForm(ProductType::class, $product);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $companyId = $this->companySelector->getCompany();
            if ($request->request->getBoolean('remove_image') && $companyId instanceof Ulid) {
                $this->imageStorage->delete($product->getImagePath(), $companyId);
                $product->setImagePath(null);
            }

            $imageFile = $form->get('imageFile')->getData();
            if ($imageFile instanceof UploadedFile && $companyId instanceof Ulid) {
                try {
                    $product->setImagePath($this->imageStorage->store($imageFile, $companyId, $product->getImagePath()));
                } catch (InvalidArgumentException $e) {
                    $this->addFlash('danger', $e->getMessage());

                    return $this->render('@SolidInvoiceCore/Product/form.html.twig', [
                        'form' => $form,
                        'is_edit' => true,
                        'product' => $product,
                    ]);
                }
            }

            $this->productRepository->save($product);
            $this->addFlash('success', 'product.flash.updated');

            return $this->redirectToRoute('_products_index');
        }

        return $this->render('@SolidInvoiceCore/Product/form.html.twig', [
            'form' => $form,
            'is_edit' => true,
            'product' => $product,
        ]);
    }
}
