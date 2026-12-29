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

namespace SolidInvoice\InvoiceBundle\Repository;

use DateTimeImmutable;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\InvoicePaymentRequest;

/**
 * @extends ServiceEntityRepository<InvoicePaymentRequest>
 */
class InvoicePaymentRequestRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, InvoicePaymentRequest::class);
    }

    public function findLatestAcceptedForInvoice(Invoice $invoice): ?InvoicePaymentRequest
    {
        return $this->createQueryBuilder('pr')
            ->where('pr.invoice = :invoice')
            ->andWhere('pr.status = :status')
            ->setParameter('invoice', $invoice->getId(), 'ulid')
            ->setParameter('status', InvoicePaymentRequest::STATUS_ACCEPTED)
            ->orderBy('pr.sentAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function countAcceptedSince(Invoice $invoice, DateTimeImmutable $since): int
    {
        return (int) $this->createQueryBuilder('pr')
            ->select('COUNT(pr.id)')
            ->where('pr.invoice = :invoice')
            ->andWhere('pr.status = :status')
            ->andWhere('pr.sentAt >= :since')
            ->setParameter('invoice', $invoice->getId(), 'ulid')
            ->setParameter('status', InvoicePaymentRequest::STATUS_ACCEPTED)
            ->setParameter('since', $since)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function save(InvoicePaymentRequest $paymentRequest): void
    {
        $em = $this->getEntityManager();
        $em->persist($paymentRequest);
        $em->flush();
    }
}
