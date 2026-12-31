<?php

declare(strict_types=1);

namespace SolidInvoice\CoreBundle\Service;

use SolidInvoice\CoreBundle\Entity\Product;
use SolidInvoice\CoreBundle\Entity\Storefront;
use SolidInvoice\CoreBundle\Repository\ProductRepository;
use SolidInvoice\TaxBundle\Entity\Tax;
use SolidInvoice\TaxBundle\Enum\TaxType;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Uid\Ulid;

final readonly class StorefrontProducts
{
    public function __construct(private ProductRepository $products)
    {
    }

    /** @return list<Product> */
    public function published(Storefront $storefront): array
    {
        if (! $storefront->showsProducts() || $storefront->productIds === []) {
            return [];
        }
        $qb = $this->products->createQueryBuilder('p')
            ->where('p.company = :company AND p.active = true')
            ->setParameter('company', $storefront->company->getId(), UlidType::NAME)
            ->orderBy('p.name', 'ASC')
            ->addOrderBy('p.id', 'ASC');
        $ids = [];
        foreach (array_slice($storefront->productIds, 0, 100) as $id) {
            if (! is_string($id) || ! Ulid::isValid($id)) {
                continue;
            }
            $key = 'published' . count($ids);
            $ids[] = ':' . $key;
            $qb->setParameter($key, Ulid::fromString($id), UlidType::NAME);
        }
        if ($ids === []) {
            return [];
        }
        $qb->andWhere('p.id IN (' . implode(', ', $ids) . ')');

        return $qb->getQuery()->getResult();
    }

    public function findPublished(Storefront $storefront, string $id): ?Product
    {
        if (! $storefront->showsProducts() || ! Ulid::isValid($id) || ! in_array($id, array_slice($storefront->productIds, 0, 100), true)) {
            return null;
        }

        // Public image and request endpoints must check the same explicit
        // tenant-specific publication list, without loading every product.
        $product = $this->products->createQueryBuilder('p')
            ->where('p.company = :company AND p.active = true AND p.id = :id')
            ->setParameter('company', $storefront->company->getId(), UlidType::NAME)
            ->setParameter('id', Ulid::fromString($id), UlidType::NAME)
            ->getQuery()
            ->getOneOrNullResult();

        return $product instanceof Product && $product->getId()?->toBase32() === $id ? $product : null;
    }

    /** @return array<string,mixed> */
    public function snapshot(Product $product, Storefront $storefront): array
    {
        $taxes = [];
        foreach ($product->getConfiguredTaxes() as $tax) {
            if (! $tax instanceof Tax || ! $tax->getCompany()->getId()->equals($storefront->company->getId())) {
                continue;
            }
            $taxes[] = [
                'name' => (string) $tax->getName(),
                'rate' => (string) ($tax->getRate() ?? 0),
                'category' => $tax->getCategory()->value,
                'type' => $tax->getType() ?? TaxType::Exclusive->value,
                'compound' => $tax->isCompound(),
            ];
        }

        return [
            'id' => $product->getId()?->toBase32(),
            'name' => $product->getName(),
            'description' => (string) $product->getDescription(),
            'size' => $product->getSize(),
            'colour' => $product->getColour(),
            'price' => (string) $product->getPrice(),
            'currency' => 'CAD',
            'taxes' => $taxes,
        ];
    }
}
