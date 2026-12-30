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

namespace SolidInvoice\InvoiceBundle\Action;

use DateInterval;
use DateTimeImmutable;
use Generator;
use Psr\Log\LoggerInterface;
use SolidInvoice\CoreBundle\Company\CompanySelectorInterface;
use SolidInvoice\CoreBundle\Locale\SupportedLocales;
use SolidInvoice\CoreBundle\Response\FlashResponse;
use SolidInvoice\InvoiceBundle\Email\ManualInvoiceReminderEmail;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\InvoicePaymentRequest;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\InvoiceBundle\Repository\InvoicePaymentRequestRepository;
use SolidInvoice\MailerBundle\Service\CentralizedEmailPolicy;
use SolidWorx\Platform\PlatformBundle\Security\EmailVerification\EmailVerificationGateInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Component\Uid\Ulid;
use Symfony\Contracts\Translation\TranslatorInterface;
use function in_array;

/**
 * @see \SolidInvoice\InvoiceBundle\Tests\Action\SendManualReminderTest
 */
final class SendManualReminder extends AbstractController
{
    public const int COOLDOWN_MINUTES = 15;
    public const int MAX_REQUESTS_PER_24H = 3;

    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly RouterInterface $router,
        private readonly LoggerInterface $logger,
        private readonly EmailVerificationGateInterface $emailVerificationGate,
        private readonly ?CentralizedEmailPolicy $centralizedEmailPolicy = null,
        private readonly ?InvoicePaymentRequestRepository $paymentRequestRepository = null,
        private readonly ?CompanySelectorInterface $companySelector = null,
        private readonly ?TranslatorInterface $translator = null,
        private readonly ?LocaleSwitcher $localeSwitcher = null,
    ) {
    }

    public function __invoke(Request $request, Invoice $invoice): RedirectResponse
    {
        if ($this->companySelector instanceof CompanySelectorInterface) {
            $activeCompanyId = $this->companySelector->getCompany();
            if (! $activeCompanyId instanceof Ulid || ! $invoice->getCompany()->getId()->equals($activeCompanyId)) {
                throw new AccessDeniedHttpException();
            }
        }

        if (! $this->isCsrfTokenValid('send_manual_reminder', $request->request->get('_token'))) {
            return $this->createErrorResponse($invoice, 'invoice.manual_reminder.error.invalid_csrf');
        }

        if ($this->emailVerificationGate->isGated()) {
            $route = $this->router->generate('_invoices_view', ['id' => $invoice->getId()]);

            return new class($route) extends RedirectResponse implements FlashResponse {
                public function getFlash(): Generator
                {
                    yield FlashResponse::FLASH_ERROR => 'email_verification.flash.send_reminder';
                }
            };
        }

        // Only allow payment requests for unpaid or partially paid invoices (Pending / Overdue) with remaining balance
        if (! in_array($invoice->getStatus(), [InvoiceStatus::Pending, InvoiceStatus::Overdue], true) || ($invoice->getTotal()->isPositive() && $invoice->getBalance()->isNegativeOrZero())) {
            return $this->createErrorResponse($invoice, 'invoice.payment_request.error.invalid_status');
        }

        // Check if invoice has contacts to send to
        if ($invoice->getUsers()->isEmpty()) {
            return $this->createErrorResponse($invoice, 'invoice.manual_reminder.error.no_contacts');
        }

        // Never report false success when centralized transport is missing/null or sender domain is unverified
        $blockingReason = $this->centralizedEmailPolicy?->getBlockingReasonKey();
        if ($blockingReason !== null) {
            return $this->createWarningResponse($invoice, $blockingReason);
        }

        $now = new DateTimeImmutable();

        // Duplicate-send protection (cooldown) & 24h rate limit per invoice
        if ($this->paymentRequestRepository instanceof InvoicePaymentRequestRepository) {
            $latest = $this->paymentRequestRepository->findLatestAcceptedForInvoice($invoice);
            if ($latest instanceof InvoicePaymentRequest) {
                $cooldownBoundary = $now->sub(new DateInterval('PT' . self::COOLDOWN_MINUTES . 'M'));
                if ($latest->getSentAt() > $cooldownBoundary) {
                    return $this->createWarningResponse($invoice, 'invoice.payment_request.error.cooldown');
                }
            }

            $dayAgo = $now->sub(new DateInterval('PT24H'));
            $recentCount = $this->paymentRequestRepository->countAcceptedSince($invoice, $dayAgo);
            if ($recentCount >= self::MAX_REQUESTS_PER_24H) {
                return $this->createWarningResponse($invoice, 'invoice.payment_request.error.rate_limit');
            }
        }

        $selectedLocale = $request->request->get('email_locale');
        if ($selectedLocale !== null && ! in_array($selectedLocale, SupportedLocales::SUPPORTED, true)) {
            return $this->createErrorResponse($invoice, 'invoice.payment_request.error.invalid_locale');
        }

        $previousRequestLocale = $request->getLocale();
        $previousLocale = $this->localeSwitcher?->getLocale();
        $locale = $selectedLocale ?? $previousRequestLocale;
        $subject = $this->translator?->trans('invoice.payment_request.subject', ['%id%' => $invoice->getInvoiceId()], 'email', $locale);

        // Send payment request email
        try {
            // All synchronous mail rendering, including the PDF and offline instructions,
            // uses the selected language independently of the operator's UI.
            $request->setLocale($locale);
            $this->localeSwitcher?->setLocale($locale);
            $email = new ManualInvoiceReminderEmail($invoice, $subject);
            $email->locale($locale);
            $this->mailer->send($email);

            $this->recordPaymentRequest($invoice, $now, InvoicePaymentRequest::STATUS_ACCEPTED, null);

            $this->logger->info('Manual reminder sent for invoice', [
                'invoice_id' => $invoice->getInvoiceId(),
                'company_id' => $invoice->getCompany()->getId()->toRfc4122(),
            ]);

            return $this->createSuccessResponse($invoice);
        } catch (TransportExceptionInterface $e) {
            $safeError = $this->centralizedEmailPolicy?->sanitizeError($e->getMessage()) ?? $e->getMessage();

            $this->recordPaymentRequest($invoice, $now, InvoicePaymentRequest::STATUS_FAILED, $safeError);

            $this->logger->error('Failed to send manual reminder', [
                'invoice_id' => $invoice->getInvoiceId(),
                'company_id' => $invoice->getCompany()->getId()->toRfc4122(),
                'exception' => $safeError,
            ]);

            return $this->createErrorResponse($invoice, 'invoice.manual_reminder.error.send_failed');
        } finally {
            $request->setLocale($previousRequestLocale);
            if ($previousLocale !== null) {
                $this->localeSwitcher?->setLocale($previousLocale);
            }
        }
    }

    private function recordPaymentRequest(Invoice $invoice, DateTimeImmutable $sentAt, string $status, ?string $failureReason): void
    {
        if (! $this->paymentRequestRepository instanceof InvoicePaymentRequestRepository) {
            return;
        }

        $record = (new InvoicePaymentRequest())
            ->setInvoice($invoice)
            ->setSentAt($sentAt)
            ->setStatus($status)
            ->setBalanceAmount($invoice->getBalance())
            ->setCurrencyCode($invoice->getCurrency()->getCode())
            ->setRecipientCount($invoice->getUsers()->count())
            ->setFailureReason($failureReason);

        $record->setCompany($invoice->getCompany());

        $this->paymentRequestRepository->save($record);
    }

    private function createSuccessResponse(Invoice $invoice): RedirectResponse
    {
        $route = $this->router->generate('_invoices_view', ['id' => $invoice->getId()]);

        return new class($route) extends RedirectResponse implements FlashResponse {
            public function getFlash(): Generator
            {
                yield FlashResponse::FLASH_SUCCESS => 'invoice.manual_reminder.success';
            }
        };
    }

    private function createWarningResponse(Invoice $invoice, string $messageKey): RedirectResponse
    {
        $route = $this->router->generate('_invoices_view', ['id' => $invoice->getId()]);

        return new class($route, $messageKey) extends RedirectResponse implements FlashResponse {
            public function __construct(
                string $url,
                private readonly string $messageKey,
            ) {
                parent::__construct($url);
            }

            public function getFlash(): Generator
            {
                yield FlashResponse::FLASH_WARNING => $this->messageKey;
            }
        };
    }

    private function createErrorResponse(Invoice $invoice, string $messageKey): RedirectResponse
    {
        $route = $this->router->generate('_invoices_view', ['id' => $invoice->getId()]);

        return new class($route, $messageKey) extends RedirectResponse implements FlashResponse {
            public function __construct(
                string $url,
                private readonly string $messageKey,
            ) {
                parent::__construct($url);
            }

            public function getFlash(): Generator
            {
                yield FlashResponse::FLASH_ERROR => $this->messageKey;
            }
        };
    }
}
