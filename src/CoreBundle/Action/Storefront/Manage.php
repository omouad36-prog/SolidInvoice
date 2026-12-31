<?php

declare(strict_types=1);

namespace SolidInvoice\CoreBundle\Action\Storefront;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Entity\Product;
use SolidInvoice\CoreBundle\Entity\Storefront;
use SolidInvoice\CoreBundle\Entity\StorefrontRequest;
use SolidInvoice\CoreBundle\Service\StorefrontQuoteDraft;
use SolidInvoice\CoreBundle\Service\StorefrontEligibility;
use SolidInvoice\CoreBundle\Service\StorefrontLogoProcessor;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Ulid;
use Symfony\Contracts\Translation\TranslatorInterface;

final class Manage extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CompanySelector $selector,
        private readonly StorefrontQuoteDraft $drafts,
        private readonly StorefrontEligibility $eligibility,
        private readonly StorefrontLogoProcessor $logos,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function settings(Request $request): Response
    {
        $company = $this->activeCompany();
        $shop = $this->em->getRepository(Storefront::class)->findOneBy(['company' => $company]) ?? new Storefront($company);
        $products = $this->em->getRepository(Product::class)->findBy(['company' => $company, 'active' => true], ['name' => 'ASC']);
        $error = null;
        if ($request->isMethod('POST') && (int) $request->server->get('CONTENT_LENGTH', 0) > StorefrontLogoProcessor::MAX_POST_BYTES) {
            // PHP discards POST data at post_max_size; explain the bounded limit
            // without attempting any settings mutation or treating it as CSRF.
            $error = 'logo_too_large';
        } elseif ($request->isMethod('POST')) {
            if (! $this->isCsrfTokenValid('storefront_settings_' . $company->getId(), $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }

            $slug = strtolower(trim($request->request->getString('slug')));
            $mode = $request->request->getString('mode');
            $palette = $request->request->getString('palette', 'green');
            $description = trim($request->request->getString('description'));
            $email = trim($request->request->getString('contact_email'));
            $phone = trim($request->request->getString('contact_phone'));
            $hours = trim($request->request->getString('hours'));
            $publishedIds = $request->request->all('product_ids');
            $enabled = $request->request->getBoolean('enabled');
            $logo = $request->files->get('logo');
            $validIds = [];
            foreach ($products as $product) {
                $validIds[] = $product->getId()?->toBase32();
            }
            if (! preg_match('/^[a-z0-9][a-z0-9-]{1,62}[a-z0-9]$/D', $slug) ||
                ! in_array($mode, ['shop', 'services', 'both'], true) ||
                ! in_array($palette, ['green', 'navy', 'charcoal', 'plum'], true) ||
                mb_strlen($description) > 2000 || mb_strlen($hours) > 500 ||
                ($email !== '' && (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255)) ||
                mb_strlen($phone) > 64 || count($publishedIds) > 100 ||
                count(array_filter($publishedIds, static fn ($id): bool => ! is_string($id) || ! in_array($id, $validIds, true))) > 0
            ) {
                $error = 'invalid';
            } elseif ($enabled && $mode === 'shop' && $publishedIds === []) {
                $error = 'products_required';
            } else {
                $existing = $this->em->getRepository(Storefront::class)->findOneBy(['slug' => $slug]);
                // Tenant filter can hide another company's slug; database unique constraint
                // handles that race and returns the same unavailable-slug result.
                if ($existing instanceof Storefront && ! $existing->company->getId()->equals($company->getId())) {
                    $error = 'slug_taken';
                }
                $logoMime = $shop->logoMime;
                $logoData = $shop->logoData;
                if ($request->request->getBoolean('remove_logo')) {
                    $logoMime = $logoData = null;
                }
                if ($error === null && $logo instanceof UploadedFile) {
                    try {
                        $normalized = $this->logos->process($logo);
                        $logoMime = $normalized['mime'];
                        $logoData = $normalized['data'];
                    } catch (\InvalidArgumentException $exception) {
                        $error = $exception->getMessage();
                    }
                } elseif ($error === null && $logo !== null) {
                    $error = 'logo_invalid';
                }
                if ($error === null) {
                    $shop->slug = $slug;
                    $shop->mode = $mode;
                    $shop->palette = $palette;
                    $shop->enabled = $enabled;
                    $shop->description = $description;
                    $shop->contactEmail = $email;
                    $shop->contactPhone = $phone;
                    $shop->hours = $hours;
                    $shop->productIds = array_values(array_unique($publishedIds));
                    $shop->logoMime = $logoMime;
                    $shop->logoData = $logoData;
                    try {
                        $this->em->persist($shop);
                        $this->em->flush();
                    } catch (UniqueConstraintViolationException) {
                        $this->addFlash('error', $this->translator->trans('storefront.error.slug_taken', [], 'storefront'));
                        return $this->redirectToRoute('_storefront_settings', [], Response::HTTP_SEE_OTHER);
                    }

                    return $this->redirectToRoute('_storefront_settings', ['saved' => '1'], Response::HTTP_SEE_OTHER);
                }
            }
        }

        return $this->render('@SolidInvoiceCore/Storefront/settings.html.twig', [
            'shop' => $shop,
            'products' => $products,
            'company' => $company,
            'error' => $error,
            'saved' => $request->query->getString('saved') === '1',
        ]);
    }

    public function inbox(Request $request): Response
    {
        $company = $this->activeCompany();
        $requests = $this->em->getRepository(StorefrontRequest::class)->findBy(
            ['company' => $company],
            ['createdAt' => 'DESC'],
            200,
        );

        return $this->render('@SolidInvoiceCore/Storefront/inbox.html.twig', ['requests' => $requests, 'review' => $request->query->getString('review') === '1']);
    }

    public function update(Request $request, string $id): Response
    {
        $company = $this->activeCompany();
        if (! Ulid::isValid($id) || ! $this->isCsrfTokenValid('storefront_update_' . $id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $action = $request->request->getString('action');
        if (! in_array($action, ['accepted', 'declined', 'draft'], true)) {
            throw $this->createNotFoundException();
        }

        // A lock makes review/draft conversion idempotent under simultaneous clicks.
        $quote = $this->em->wrapInTransaction(function () use ($id, $company, $action) {
            $submission = $this->em->getRepository(StorefrontRequest::class)->createQueryBuilder('r')
                ->where('r.id = :id AND r.company = :company')
                ->setParameter('id', Ulid::fromString($id), \Symfony\Bridge\Doctrine\Types\UlidType::NAME)
                ->setParameter('company', $company->getId(), \Symfony\Bridge\Doctrine\Types\UlidType::NAME)
                ->getQuery()
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->getOneOrNullResult();
            if (! $submission instanceof StorefrontRequest) {
                // End the transaction normally; throwing inside wrapInTransaction
                // would close Doctrine's manager for an ordinary denied lookup.
                return false;
            }
            if ($action === 'draft') {
                if ($submission->quote !== null) {
                    return $submission->quote;
                }
                if ($submission->convertedAt !== null || $submission->status === 'declined') {
                    return null;
                }

                $draft = $this->drafts->create($submission);
                if ($draft !== null) {
                    $submission->quote = $draft;
                    $submission->convertedAt = new \DateTimeImmutable();
                    $submission->status = 'accepted';
                }

                return $draft;
            }
            if ($submission->status === 'new') {
                $submission->status = $action;
            }

            return null;
        });
        if ($quote === false) {
            throw $this->createNotFoundException();
        }
        if ($quote !== null) {
            return $this->redirectToRoute('_quotes_edit', ['id' => $quote->getId()], Response::HTTP_SEE_OTHER);
        }

        return $this->redirectToRoute('_storefront_inbox', ['review' => $action === 'draft' ? '1' : '0'], Response::HTTP_SEE_OTHER);
    }

    private function activeCompany(): Company
    {
        $id = $this->selector->getCompany();
        $user = $this->getUser();
        if (! $id instanceof Ulid || ! $user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        foreach ($user->getCompanies() as $company) {
            if ($company->getId()->equals($id) && $this->eligibility->allows($company)) {
                return $company;
            }
        }
        throw $this->createAccessDeniedException();
    }
}
