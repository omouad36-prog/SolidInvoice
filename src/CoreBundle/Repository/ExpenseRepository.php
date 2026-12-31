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

use Brick\Math\BigInteger;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SolidInvoice\CoreBundle\Entity\Expense;

/**
 * @extends ServiceEntityRepository<Expense>
 */
final class ExpenseRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Expense::class);
    }

    public function save(Expense $expense): void
    {
        $em = $this->getEntityManager();
        $em->persist($expense);
        $em->flush();
    }

    public function delete(Expense $expense): void
    {
        $em = $this->getEntityManager();
        $em->remove($expense);
        $em->flush();
    }

    /**
     * @return list<Expense>
     */
    public function findAllOrdered(?DateTimeImmutable $from = null, ?DateTimeImmutable $to = null, ?string $category = null): array
    {
        $qb = $this->createQueryBuilder('e')
            ->orderBy('e.expenseDate', 'DESC')
            ->addOrderBy('e.created', 'DESC');

        if ($from instanceof DateTimeImmutable) {
            $qb->andWhere('e.expenseDate >= :from')->setParameter('from', $from, Types::DATE_IMMUTABLE);
        }
        if ($to instanceof DateTimeImmutable) {
            $qb->andWhere('e.expenseDate <= :to')->setParameter('to', $to, Types::DATE_IMMUTABLE);
        }
        if ($category !== null && $category !== '') {
            $qb->andWhere('e.category = :category')->setParameter('category', $category);
        }

        /** @var list<Expense> $results */
        $results = $qb->getQuery()->getResult();

        return $results;
    }

    public function getTotalAmount(?DateTimeImmutable $from = null, ?DateTimeImmutable $to = null): BigInteger
    {
        $total = BigInteger::zero();
        foreach ($this->findAllOrdered($from, $to) as $expense) {
            $total = $total->plus($expense->getAmount()->toBigInteger());
        }

        return $total;
    }

    public function getTotalTaxAmount(?DateTimeImmutable $from = null, ?DateTimeImmutable $to = null): BigInteger
    {
        $total = BigInteger::zero();
        foreach ($this->findAllOrdered($from, $to) as $expense) {
            if ($expense->getTaxAmount() !== null) {
                $total = $total->plus($expense->getTaxAmount()->toBigInteger());
            }
        }

        return $total;
    }
}
