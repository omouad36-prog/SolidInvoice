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
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Enum\CompanyAccessStatus;
use SolidInvoice\CoreBundle\Security\PlatformOwnerChecker;
use Symfony\Bridge\Doctrine\Types\UlidType;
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

        $action = (string) $request->request->get('action', '');
        $paymentReference = trim((string) $request->request->get('payment_reference', ''));
        $notes = trim((string) $request->request->get('notes', ''));
        $revision = (string) $request->request->get('revision', '');

        if (! in_array($action, ['activate', 'renew', 'pilot', 'suspend', 'expire', 'pending', 'resume'], true)) {
            return $this->reject('commercial_access.flash.invalid_action');
        }
        if ($request->request->get('confirmed') !== '1') {
            return $this->reject('commercial_access.flash.confirm_required');
        }
        if (mb_strlen($paymentReference) > 128 || mb_strlen($notes) > 1000) {
            return $this->reject('commercial_access.flash.invalid_details');
        }
        if (in_array($action, ['activate', 'renew'], true) && $paymentReference === '') {
            return $this->reject('commercial_access.flash.payment_reference_required');
        }

        $companyId = Ulid::fromString($id);

        // A no-op UPDATE takes the company row's write lock on PostgreSQL,
        // MySQL and SQLite before loading current access state. This serializes
        // competing actions without a schema change or process-local lock.
        $error = $this->entityManager->getConnection()->transactional(function (Connection $connection) use ($companyId, $revision, $action, $paymentReference, $notes): ?string {
            $connection->executeStatement(
                'UPDATE companies SET access_status = access_status WHERE id = :id',
                ['id' => $companyId],
                ['id' => UlidType::NAME],
            );
            $company = $this->entityManager->getRepository(Company::class)->find($companyId);
            if (! $company instanceof Company) {
                throw new NotFoundHttpException('Company not found.');
            }
            $this->entityManager->refresh($company);

            if (! hash_equals($company->getAccessRevision(), $revision)) {
                return 'commercial_access.flash.stale_access';
            }

            $now = new DateTimeImmutable('now');
            $expiresAt = $company->getAccessExpiresAt();
            $hasUnexpiredTerm = $expiresAt !== null && $expiresAt > $now;
            $paidAction = in_array($action, ['activate', 'renew'], true);
            if ($paidAction && $paymentReference === $company->getAccessPaymentReference()) {
                return 'commercial_access.flash.duplicate_reference';
            }
            // Never overwrite unused paid term time with a fresh activation or pilot.
            // Renewal is additive, and resume simply restores the remaining term.
            if ($action === 'activate' && $hasUnexpiredTerm && (! $company->isAccessIsPilot() || $expiresAt > $now->modify('+12 months'))) {
                return 'commercial_access.flash.existing_term';
            }
            if ($action === 'pilot' && $hasUnexpiredTerm && (! $company->isAccessIsPilot() || $expiresAt > $now->modify('+12 months'))) {
                return 'commercial_access.flash.existing_term';
            }
            if ($action === 'resume' && (! $hasUnexpiredTerm || ! in_array($company->getAccessStatus(), [CompanyAccessStatus::Suspended, CompanyAccessStatus::Pending], true))) {
                return 'commercial_access.flash.invalid_resume';
            }

            $reference = $paymentReference === '' ? null : $paymentReference;
            $accessNotes = $notes === '' ? null : $notes;
            match ($action) {
                'activate' => $company->activateAnnual($now, $reference, $accessNotes),
                'renew' => $company->renewAnnual($now, $reference, $accessNotes),
                'pilot' => $company->grantPilot($now, $now->modify('+12 months'), $accessNotes),
                'suspend' => $company->suspend($accessNotes),
                'expire' => $company->markExpired($now, $accessNotes),
                'pending' => $company->markPending($accessNotes),
                'resume' => $company->setAccessStatus(CompanyAccessStatus::Active),
            };
            if ($action === 'resume' && $accessNotes !== null) {
                $company->setAccessNotes($accessNotes);
            }

            $this->entityManager->flush();
            return null;
        });

        if ($error !== null) {
            return $this->reject($error);
        }

        $this->addFlash('success', 'commercial_access.flash.updated');

        return $this->redirectToRoute('_platform_access_index');
    }

    private function reject(string $message): RedirectResponse
    {
        $this->addFlash('danger', $message);

        return $this->redirectToRoute('_platform_access_index');
    }
}
