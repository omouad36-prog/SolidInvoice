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

namespace SolidInvoice\InvoiceBundle\MessageHandler;

use DateTimeInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Locale\SupportedLocales;
use SolidInvoice\InvoiceBundle\Email\InvoiceReminderEmail;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\InvoiceBundle\Entity\InvoiceReminder;
use SolidInvoice\InvoiceBundle\Entity\ReminderStatus;
use SolidInvoice\InvoiceBundle\Entity\ReminderType;
use SolidInvoice\InvoiceBundle\Enum\InvoiceStatus;
use SolidInvoice\InvoiceBundle\Message\SendInvoiceReminderMessage;
use SolidInvoice\InvoiceBundle\Notification\InvoiceReminderNotification;
use SolidInvoice\InvoiceBundle\Notification\InvoiceReminderStoppedNotification;
use SolidInvoice\InvoiceBundle\Repository\InvoiceReminderRepository;
use SolidInvoice\MailerBundle\Service\CentralizedEmailPolicy;
use SolidInvoice\NotificationBundle\Notification\NotificationManager;
use SolidInvoice\SaasBundle\Feature\Feature;
use SolidInvoice\SettingsBundle\SystemConfig;
use SolidInvoice\UserBundle\Entity\UserSetting;
use SolidInvoice\UserBundle\Enum\UserSettingType;
use SolidWorx\Platform\PlatformBundle\Feature\FeatureGate;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Translation\LocaleSwitcher;
use Throwable;
use function assert;
use function in_array;
use function is_string;
use function trim;

#[AsMessageHandler]
final readonly class SendInvoiceReminderHandler
{
    public function __construct(
        private ManagerRegistry $registry,
        private CompanySelector $companySelector,
        private MailerInterface $mailer,
        private NotificationManager $notificationManager,
        private SystemConfig $systemConfig,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private InvoiceReminderRepository $reminderRepository,
        private FeatureGate $featureGate,
        private ?CentralizedEmailPolicy $centralizedEmailPolicy = null,
        private ?LocaleSwitcher $localeSwitcher = null,
        #[Autowire('%env(SOLIDINVOICE_COMMERCIAL_ACCESS_ENFORCEMENT)%')]
        private string $commercialAccessEnforcement = '1',
    ) {
    }

    public function __invoke(SendInvoiceReminderMessage $message): void
    {
        $entityManager = $this->registry->getManagerForClass(Invoice::class);
        assert($entityManager instanceof EntityManagerInterface);

        $previousLocale = $this->localeSwitcher?->getLocale() ?? \Locale::getDefault();

        try {
            // Set company context for this invoice
            $this->companySelector->switchCompany($message->companyId);

            // Switch to the company's configured language (defaulting to Canadian French)
            $companyLocale = $this->resolveCompanyLocale($entityManager, $message);
            if ($this->localeSwitcher instanceof LocaleSwitcher) {
                $this->localeSwitcher->setLocale($companyLocale);
            }
            \Locale::setDefault($companyLocale);

            // Skip (and log) when the SaaS automated_reminders feature is disabled for the
            // current plan — discard the message instead of letting it retry.
            if (! $this->featureGate->isEnabled(Feature::AutomatedReminders->value)) {
                $this->logger->info('Automated reminders feature is disabled for plan, skipping reminder', [
                    'company_id' => $message->companyId->toString(),
                    'invoice_id' => $message->invoiceId->toString(),
                    'reminder_type' => $message->reminderType->value,
                ]);
                return;
            }

            // Check if reminders are enabled for this company
            if (! $this->isRemindersEnabled($message->reminderType)) {
                $this->logger->info('Invoice reminders are disabled for company', [
                    'company_id' => $message->companyId->toString(),
                    'invoice_id' => $message->invoiceId->toString(),
                    'reminder_type' => $message->reminderType->value,
                ]);
                return;
            }

            // Load the invoice
            $invoice = $entityManager->find(Invoice::class, $message->invoiceId);

            if (! $invoice instanceof Invoice) {
                $this->logger->warning('Invoice not found for reminder', [
                    'invoice_id' => $message->invoiceId->toString(),
                    'company_id' => $message->companyId->toString(),
                ]);
                return;
            }

            // Check the owning company at actual delivery time, not just dispatch.
            if (! $invoice->getCompany()->allowsCommercialOperations($this->commercialAccessEnforcement, $this->clock->now())) {
                return;
            }

            $this->sendReminder($invoice, $message, $entityManager);
        } finally {
            // Always restore previous locale and company context, even if an error occurred
            if ($this->localeSwitcher instanceof LocaleSwitcher) {
                $this->localeSwitcher->setLocale($previousLocale);
            } else {
                \Locale::setDefault($previousLocale);
            }
            $this->companySelector->reset();
        }
    }

    private function resolveCompanyLocale(EntityManagerInterface $entityManager, SendInvoiceReminderMessage $message): string
    {
        $configured = $this->systemConfig->get('system/company/locale');
        if (is_string($configured) && trim($configured) !== '') {
            return SupportedLocales::normalize($configured);
        }

        try {
            $company = $entityManager->find(Company::class, $message->companyId);
            if ($company instanceof Company) {
                foreach ($company->getUsers() as $user) {
                    $setting = $entityManager->getRepository(UserSetting::class)->findOneBy([
                        'user' => $user,
                        'key' => UserSettingType::Locale,
                    ]);
                    if ($setting instanceof UserSetting && trim($setting->getValue()) !== '') {
                        return SupportedLocales::normalize($setting->getValue());
                    }
                }
            }
        } catch (Throwable) {
            // Fall back cleanly to default Canadian French locale
        }

        return SupportedLocales::DEFAULT_LOCALE;
    }

    private function sendReminder(Invoice $invoice, SendInvoiceReminderMessage $message, EntityManagerInterface $entityManager): void
    {
        // Stop reminders immediately if the invoice has been fully paid, cancelled, archived, or is still a draft
        if (! in_array($invoice->getStatus(), [InvoiceStatus::Pending, InvoiceStatus::Overdue], true) || ($invoice->getTotal()->isPositive() && $invoice->getBalance()->isNegativeOrZero())) {
            $this->logger->info('Invoice is paid, closed, or has zero balance; stopping automated reminder', [
                'invoice_id' => $invoice->getInvoiceId(),
                'status' => $invoice->getStatus()->value,
                'reminder_type' => $message->reminderType->value,
                'company_id' => $message->companyId->toString(),
            ]);
            return;
        }

        // Check if this reminder has already been sent (idempotency guard)
        if ($this->reminderRepository->hasReminderBeenSent($invoice, $message->reminderType)) {
            $this->logger->info('Reminder already sent, skipping duplicate creation', [
                'invoice_id' => $invoice->getInvoiceId(),
                'reminder_type' => $message->reminderType->value,
                'company_id' => $message->companyId->toString(),
            ]);
            return;
        }

        $contacts = $invoice->getUsers();

        if ($contacts->isEmpty()) {
            $this->logger->warning('Cannot send reminder: invoice has no contacts', [
                'invoice_id' => $invoice->getInvoiceId(),
                'company_id' => $message->companyId->toString(),
            ]);
            return;
        }

        // Send email to client contacts
        $email = new InvoiceReminderEmail($invoice, $message->reminderType, $message->daysUntilDue);
        $emailSent = false;
        $failureReason = null;

        $blockingReason = $this->centralizedEmailPolicy?->getBlockingReasonKey();
        if ($blockingReason !== null) {
            $failureReason = 'Email delivery blocked: ' . $blockingReason;
            $this->logger->warning('Automated reminder blocked because centralized email transport is not ready', [
                'invoice_id' => $invoice->getInvoiceId(),
                'reminder_type' => $message->reminderType->value,
                'company_id' => $message->companyId->toString(),
                'reason' => $blockingReason,
            ]);
        } else {
            try {
                $this->mailer->send($email);
                $emailSent = true;

                $this->logger->info('Reminder email accepted by mail provider for client', [
                    'invoice_id' => $invoice->getInvoiceId(),
                    'reminder_type' => $message->reminderType->value,
                    'company_id' => $message->companyId->toString(),
                ]);
            } catch (TransportExceptionInterface $e) {
                $failureReason = $this->centralizedEmailPolicy?->sanitizeError($e->getMessage()) ?? 'Transport error';
                $this->logger->error('Failed to send reminder email to client', [
                    'invoice_id' => $invoice->getInvoiceId(),
                    'reminder_type' => $message->reminderType->value,
                    'company_id' => $message->companyId->toString(),
                    'error' => $failureReason,
                ]);
            }
        }

        // Create reminder record with appropriate status
        $reminder = new InvoiceReminder();
        $reminder->setInvoice($invoice);
        $reminder->setReminderType($message->reminderType);
        $reminder->setCompany($invoice->getCompany());

        if ($emailSent) {
            $reminder->setStatus(ReminderStatus::Sent);
            $reminder->setSentAt($this->clock->now());
        } else {
            $reminder->setStatus(ReminderStatus::Failed);
            $reminder->setFailureReason($failureReason);
        }

        $entityManager->persist($reminder);
        $entityManager->flush();

        // Only send internal notifications if email was successfully sent
        if ($emailSent) {
            // Send notification to internal users (optional - they can subscribe if they want)
            try {
                $this->notificationManager->sendNotification(
                    new InvoiceReminderNotification([
                        'invoice' => $invoice,
                        'reminder_type' => $message->reminderType,
                        'days_until_due' => $message->daysUntilDue,
                    ])
                );
            } catch (Throwable $e) {
                $this->logger->error('Failed to send reminder notification to users', [
                    'invoice_id' => $invoice->getInvoiceId(),
                    'reminder_type' => $message->reminderType->value,
                    'company_id' => $message->companyId->toString(),
                    'exception' => $e->getMessage(),
                ]);
            }

            // Send escalation notification to internal users after final automated reminder
            if ($message->reminderType === ReminderType::Overdue14) {
                try {
                    $daysOverdue = $this->calculateDaysOverdue($invoice);
                    $this->notificationManager->sendNotification(
                        new InvoiceReminderStoppedNotification([
                            'invoice' => $invoice,
                            'days_overdue' => $daysOverdue,
                        ])
                    );

                    $this->logger->info('Sent escalation notification after final reminder', [
                        'invoice_id' => $invoice->getInvoiceId(),
                        'days_overdue' => $daysOverdue,
                        'company_id' => $message->companyId->toString(),
                    ]);
                } catch (Throwable $e) {
                    $this->logger->error('Failed to send escalation notification', [
                        'invoice_id' => $invoice->getInvoiceId(),
                        'company_id' => $message->companyId->toString(),
                        'exception' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    private function calculateDaysOverdue(Invoice $invoice): int
    {
        if (! $invoice->getDue() instanceof DateTimeInterface) {
            return 0;
        }

        $interval = $this->clock->now()->diff($invoice->getDue());

        return $interval->days !== false ? (int) $interval->days : 0;
    }

    private function isRemindersEnabled(ReminderType $reminderType): bool
    {
        $enabled = $this->systemConfig->get('invoice/reminder/enabled');

        if ($enabled !== '1') {
            return false;
        }

        // Check reminder-type-specific settings
        if ($reminderType === ReminderType::PreDue) {
            return $this->systemConfig->get('invoice/reminder/pre_due_enabled') === '1';
        }

        // Overdue reminders are enabled if global reminders are enabled
        return true;
    }
}
