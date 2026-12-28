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

namespace SolidInvoice\CoreBundle\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SolidInvoice\CoreBundle\Entity\Product;

/**
 * @extends ServiceEntityRepository<Product>
 */
class ProductRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Product::class);
    }

    /**
     * @return list<Product>
     */
    public function findAllOrdered(): array
    {
        return $this->createQueryBuilder('p')
            ->orderBy('p.active', 'DESC')
            ->addOrderBy('p.name', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<Product>
     */
    public function findActiveOrdered(): array
    {
        return $this->createQueryBuilder('p')
            ->where('p.active = :active')
            ->setParameter('active', true)
            ->orderBy('p.name', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findDuplicate(?string $sku, string $name, ?string $size = null, ?string $colour = null): ?Product
    {
        if ($sku !== null && trim($sku) !== '') {
            $bySku = $this->createQueryBuilder('p')
                ->where('LOWER(p.sku) = :sku')
                ->setParameter('sku', mb_strtolower(trim($sku)))
                ->setMaxResults(1)
                ->getQuery()
                ->getOneOrNullResult();
            if ($bySku instanceof Product) {
                return $bySku;
            }
        }

        $qb = $this->createQueryBuilder('p')
            ->where('LOWER(p.name) = :name')
            ->setParameter('name', mb_strtolower(trim($name)))
            ->setMaxResults(1);

        if ($size !== null && trim($size) !== '') {
            $qb->andWhere('LOWER(p.size) = :size')->setParameter('size', mb_strtolower(trim($size)));
        } else {
            $qb->andWhere('p.size IS NULL OR p.size = \'\'');
        }

        if ($colour !== null && trim($colour) !== '') {
            $qb->andWhere('LOWER(p.colour) = :colour')->setParameter('colour', mb_strtolower(trim($colour)));
        } else {
            $qb->andWhere('p.colour IS NULL OR p.colour = \'\'');
        }

        $match = $qb->getQuery()->getOneOrNullResult();

        return $match instanceof Product ? $match : null;
    }

    public function save(Product $product): void
    {
        $em = $this->getEntityManager();
        $em->persist($product);
        $em->flush();
    }

    public function delete(Product $product): void
    {
        $em = $this->getEntityManager();
        $em->remove($product);
        $em->flush();
    }
}
