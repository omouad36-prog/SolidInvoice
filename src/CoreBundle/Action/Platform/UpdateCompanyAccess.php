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
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Ulid;

final class UpdateCompanyAccess extends AbstractController
{
    public function __construct(
        private readonly PlatformOwnerChecker $platformOwnerChecker,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(Request $request, string $id): RedirectResponse
    {
        if (! $this->platformOwnerChecker->isPlatformOwner($this->getUser())) {
            throw new AccessDeniedException('Platform owner access required.');
        }

        if (! Ulid::isValid($id)) {
            throw new NotFoundHttpException('Company not found.');
        }

        if (! $this->isCsrfTokenValid('platform_access_' . $id, (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'commercial_access.flash.invalid_csrf');

            return $this->redirectToRoute('_platform_access_index');
        }

        $company = $this->entityManager->getRepository(Company::class)->find(Ulid::fromString($id));
        if (! $company instanceof Company) {
            throw new NotFoundHttpException('Company not found.');
        }

        $action = (string) $request->request->get('action', '');
        $paymentReference = trim((string) $request->request->get('payment_reference', '')) ?: null;
        $notes = trim((string) $request->request->get('notes', '')) ?: null;
        $now = new DateTimeImmutable('now');

        match ($action) {
            'activate' => $company->activateAnnual($now, $paymentReference, $notes),
            'renew' => $company->renewAnnual($now, $paymentReference, $notes),
            'pilot' => $company->grantPilot($now, $now->modify('+12 months'), $notes),
            'suspend' => $company->suspend($notes),
            'expire' => $company->markExpired($now, $notes),
            'pending' => $company->markPending($notes),
            default => null,
        };

        $this->entityManager->flush();
        $this->addFlash('success', 'commercial_access.flash.updated');

        return $this->redirectToRoute('_platform_access_index');
    }
}
