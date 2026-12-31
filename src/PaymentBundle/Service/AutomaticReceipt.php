<?php

declare(strict_types=1);

namespace SolidInvoice\PaymentBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Enum\CompanyAccessStatus;
use SolidInvoice\CoreBundle\Locale\ManualEmailLocale;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\MailerBundle\Service\CentralizedEmailPolicy;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Enum\PaymentStatus;
use SolidInvoice\PaymentBundle\Repository\PaymentRepository;
use SolidInvoice\SettingsBundle\Entity\Setting;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Component\Mailer\MailerInterface;
use Throwable;

/**
 * Invoked only after a successfully recorded, authenticated offline payment.
 * The durable invoice claim is committed before SMTP; uncertain deliveries are
 * never retried automatically. Explicit manual receipts remain available.
 */
final readonly class AutomaticReceipt
{
    public const string ENABLED = 'system/automation/automatic_receipt';
    public const string LOCALE = 'system/automation/email_locale';

    public function __construct(
        private EntityManagerInterface $em,
        private CompanySelector $companies,
        private PaymentRepository $payments,
        private CentralizedEmailPolicy $policy,
        private ManualEmailLocale $locales,
        private PaymentReceiptSender $receipts,
        private MailerInterface $mailer,
    ) {
    }

    public function afterManualPayment(Payment $payment): void
    {
        try {
            $invoice = $payment->getInvoice();
            $company = $payment->getCompany();
            if (! $invoice instanceof Invoice || $invoice->getId() === null
                || $payment->getId() === null
                || $payment->getStatus() !== PaymentStatus::Captured
                || $payment->getCompleted() === null || $payment->getAmount()->isZero() || $payment->getAmount()->isNegative()
                || $payment->getMethod()?->isOffline() !== true
                || $payment->getMethod()?->getGatewayName() === 'credit'
                || ! $company->getId()->equals($invoice->getCompany()->getId())
                || ! $company->getId()->equals($payment->getMethod()?->getCompany()->getId())
                || ! $company->getId()->equals($payment->getClient()?->getCompany()->getId())
                || ! $company->getId()->equals($this->companies->getCompany())
                || $company->getEffectiveAccessStatus() !== CompanyAccessStatus::Active
                || $this->em->getConnection()->isTransactionActive()
                || ! filter_var($this->setting($invoice, self::ENABLED), FILTER_VALIDATE_BOOL)
                || $invoice->getStatus() !== InvoiceStatus::Paid
                || ! $invoice->getTotal()->isPositive()
                || ! $this->payments->getTotalPaidForInvoice($invoice)->isGreaterThanOrEqualTo($invoice->getTotal())
                || ! $invoice->getBalance()->isZero()
            ) {
                return;
            }

            // Only one attempt per invoice, even across parallel requests.
            if ($this->changeStatus($invoice, null, 'unknown') !== 1) {
                return;
            }

            $locale = $this->setting($invoice, self::LOCALE) === 'en' ? 'en' : 'fr';
            $status = 'failed';
            try {
                if ($this->policy->isReadyToSend()) {
                    $this->locales->run($locale, function () use ($payment, $invoice, $locale, &$status): void {
                        $email = $this->receipts->build($payment, $locale);
                        if ($email === null) {
                            return;
                        }
                        // Recheck the current subscription before delivery.
                        $this->em->refresh($invoice->getCompany());
                        if ($invoice->getCompany()->getEffectiveAccessStatus() !== CompanyAccessStatus::Active) {
                            return;
                        }

                        // Transport exceptions can occur after provider acceptance.
                        $status = 'unknown';
                        $this->mailer->send($email);
                        $status = 'sent';
                    });
                }
            } catch (Throwable) {
                // Keep the exact payment intact; do not log private message details.
            }
            $this->changeStatus($invoice, 'unknown', $status);
        } catch (Throwable) {
            // Mail and receipt bookkeeping must never invalidate a recorded payment.
        }
    }

    private function setting(Invoice $invoice, string $key): ?string
    {
        $setting = $this->em->getRepository(Setting::class)->findOneBy(['company' => $invoice->getCompany(), 'key' => $key]);

        return $setting instanceof Setting ? $setting->getValue() : null;
    }

    private function changeStatus(Invoice $invoice, ?string $from, string $to): int
    {
        $query = $this->em->createQueryBuilder()
            ->update(Invoice::class, 'i')
            ->set('i.automaticReceiptStatus', ':next')
            ->where('i.id = :invoice AND i.company = :company AND i.status = :paid')
            ->setParameter('next', $to)
            ->setParameter('invoice', $invoice->getId(), UlidType::NAME)
            ->setParameter('company', $invoice->getCompany()->getId(), UlidType::NAME)
            ->setParameter('paid', InvoiceStatus::Paid->value);
        if ($from === null) {
            $query->andWhere('i.automaticReceiptStatus IS NULL');
        } else {
            $query->andWhere('i.automaticReceiptStatus = :previous')->setParameter('previous', $from);
        }

        return $query->getQuery()->execute();
    }
}
