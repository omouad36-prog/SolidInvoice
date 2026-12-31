<?php

declare(strict_types=1);

namespace SolidInvoice\PaymentBundle\Service;

use SolidInvoice\CoreBundle\Pdf\Generator;
use SolidInvoice\MailerBundle\Service\CentralizedEmailPolicy;
use SolidInvoice\PaymentBundle\Email\PaymentReceiptEmail;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\SettingsBundle\SystemConfig;
use Symfony\Component\Mime\Address;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** Build a receipt for the explicitly selected invoice recipients. */
final readonly class PaymentReceiptSender
{
    public function __construct(
        private Generator $pdfGenerator,
        private Environment $twig,
        private SystemConfig $settings,
        private TranslatorInterface $translator,
        private CentralizedEmailPolicy $policy,
    ) {
    }

    public function build(Payment $payment, string $locale): ?PaymentReceiptEmail
    {
        $invoice = $payment->getInvoice();
        if ($invoice === null) {
            return null;
        }
        $recipients = [];
        foreach ($invoice->getUsers() as $contact) {
            $email = trim((string) $contact->getEmail());
            if ($contact->getCompany()->getId()->equals($invoice->getCompany()->getId()) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $recipients[strtolower($email)] = $email;
            }
        }
        if ($recipients === []) {
            return null;
        }
        $companyName = trim((string) ($this->settings->get('system/company/company_name') ?? $invoice->getCompany()->getName()));
        $invoiceId = $invoice->getInvoiceId();
        $email = new PaymentReceiptEmail($payment);
        $email->locale($locale);
        $email->subject($this->translator->trans('payment_receipt.subject', [
            '%id%' => $invoiceId,
            '%company%' => $companyName,
        ], 'email', $locale));

        foreach ($recipients as $recipient) {
            $email->addTo($recipient);
        }

        if (! $this->policy->isCentralized()) {
            $fromAddress = trim((string) $this->settings->get('email/from_address'));
            $fromName = trim((string) ($this->settings->get('email/from_name') ?? $companyName));
            if (filter_var($fromAddress, FILTER_VALIDATE_EMAIL)) {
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

        return $email;
    }
}
