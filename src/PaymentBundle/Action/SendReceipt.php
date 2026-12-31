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

namespace SolidInvoice\PaymentBundle\Action;

use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Locale\ManualEmailLocale;
use SolidInvoice\CoreBundle\Pdf\Generator;
use SolidInvoice\MailerBundle\Service\CentralizedEmailPolicy;
use SolidInvoice\PaymentBundle\Email\PaymentReceiptEmail;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\SettingsBundle\SystemConfig;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Uid\Ulid;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;
use Twig\Environment;
use function array_unique;
use function array_values;
use function filter_var;
use function preg_replace;
use function trim;
use const FILTER_VALIDATE_EMAIL;

final class SendReceipt extends AbstractController
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly Generator $pdfGenerator,
        private readonly Environment $twig,
        private readonly SystemConfig $systemConfig,
        private readonly TranslatorInterface $translator,
        private readonly CompanySelector $companySelector,
        private readonly ?CentralizedEmailPolicy $centralizedEmailPolicy = null,
        private readonly ?ManualEmailLocale $manualEmailLocale = null,
    ) {
    }

    public function __invoke(Request $request, Payment $payment): RedirectResponse
    {
        $companyId = $this->companySelector->getCompany();
        if (! $companyId instanceof Ulid || ! $payment->getCompany()->getId()->equals($companyId)) {
            throw new AccessDeniedHttpException();
        }

        $invoice = $payment->getInvoice();
        $redirect = $invoice !== null
            ? $this->redirectToRoute('_invoices_view', ['id' => $invoice->getId()])
            : $this->redirectToRoute('_payments_index');

        if (! $this->isCsrfTokenValid('send_payment_receipt_' . $payment->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'payment.receipt.invalid_csrf');

            return $redirect;
        }

        $blockingReason = $this->centralizedEmailPolicy?->getBlockingReasonKey();
        if ($blockingReason !== null) {
            $this->addFlash('warning', $blockingReason);

            return $redirect;
        }

        $recipients = [];
        if ($invoice !== null) {
            foreach ($invoice->getUsers() as $contact) {
                $email = trim((string) $contact->getEmail());
                if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                    $recipients[] = $email;
                }
            }
        }

        if ($recipients === [] && $payment->getClient() !== null) {
            foreach ($payment->getClient()->getContacts() as $contact) {
                $email = trim((string) $contact->getEmail());
                if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                    $recipients[] = $email;
                }
            }
        }

        $recipients = array_values(array_unique($recipients));
        if ($recipients === []) {
            $this->addFlash('danger', 'payment.receipt.no_recipients');

            return $redirect;
        }

        $emailLocale = ManualEmailLocale::fromRequest($request);
        if (! ManualEmailLocale::valid($emailLocale)) {
            $this->addFlash('danger', 'invoice.payment_request.error.invalid_locale');
            return $redirect;
        }

        $operation = function () use ($payment, $invoice, $recipients, $redirect, $emailLocale): RedirectResponse {
            $companyName = trim((string) ($this->systemConfig->get('system/company/company_name') ?? CentralizedEmailPolicy::PLATFORM_BRAND));
            $invoiceId = $invoice?->getInvoiceId() ?? (string) $payment->getId();

            $email = new PaymentReceiptEmail($payment);
            if ($emailLocale !== null) {
                $email->locale($emailLocale);
            }
            $email->subject($this->translator->trans('payment_receipt.subject', [
                '%id%' => $invoiceId,
                '%company%' => $companyName,
            ], 'email', $emailLocale));

            foreach ($recipients as $recipient) {
                $email->addTo($recipient);
            }

            if ($this->centralizedEmailPolicy?->isCentralized() !== true) {
                $fromAddress = trim((string) ($this->systemConfig->get('email/from_address') ?? ''));
                $fromName = trim((string) ($this->systemConfig->get('email/from_name') ?? $companyName));
                if ($fromAddress !== '' && filter_var($fromAddress, FILTER_VALIDATE_EMAIL) !== false) {
                    $email->from(new Address($fromAddress, $fromName !== '' ? $fromName : $companyName));
                }
            }

            if ($this->pdfGenerator->canPrintPdf()) {
                $html = $this->twig->render('@SolidInvoicePayment/Pdf/receipt.html.twig', [
                    'payment' => $payment,
                    'invoice' => $invoice,
                ]);
                $safeId = preg_replace('/[^A-Za-z0-9_-]+/', '-', $invoiceId) ?: 'payment';
                $email->attach($this->pdfGenerator->generate($html), 'receipt-' . $safeId . '.pdf', 'application/pdf');
            }

            try {
                $this->mailer->send($email);
                $this->addFlash('success', 'payment.receipt.sent');
            } catch (Throwable $e) {
                $safeError = $this->centralizedEmailPolicy?->sanitizeError($e->getMessage()) ?? 'Transport error';
                $this->addFlash('danger', $this->translator->trans('payment.receipt.send_failed', ['%error%' => $safeError]));
            }

            return $redirect;
        };

        return $this->manualEmailLocale !== null ? $this->manualEmailLocale->run($emailLocale, $operation) : $operation();
    }
}
