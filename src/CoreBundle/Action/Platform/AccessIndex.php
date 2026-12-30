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

namespace SolidInvoice\CoreBundle\Action\Platform;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Security\PlatformOwnerChecker;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class AccessIndex extends AbstractController
{
    public function __construct(
        private readonly PlatformOwnerChecker $platformOwnerChecker,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        if (! $this->platformOwnerChecker->isPlatformOwner($this->getUser())) {
            throw new AccessDeniedException('Platform owner access required.');
        }

        $filters = $this->entityManager->getFilters();
        $wasEnabled = $filters->isEnabled('company');
        if ($wasEnabled) {
            $filters->suspend('company');
        }

        try {
            /** @var list<Company> $companies */
            $companies = $this->entityManager
                ->getRepository(Company::class)
                ->createQueryBuilder('c')
                ->leftJoin('c.users', 'u')
                ->addSelect('u')
                ->orderBy('c.name', 'ASC')
                ->getQuery()
                ->getResult();
        } finally {
            if ($wasEnabled) {
                $filters->restore('company');
            }
        }

        return $this->render('@SolidInvoiceCore/Platform/access.html.twig', [
            'companies' => $companies,
            'now' => new DateTimeImmutable('now'),
        ]);
    }
}
