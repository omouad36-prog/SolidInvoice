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

namespace SolidInvoice\InvoiceBundle\Listener\Mailer;

use SolidInvoice\InvoiceBundle\Email\InvoiceReminderEmail;
use SolidInvoice\InvoiceBundle\Email\ManualInvoiceReminderEmail;
use SolidInvoice\InvoiceBundle\Entity\ReminderType;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @see \SolidInvoice\InvoiceBundle\Tests\Listener\Mailer\ReminderSubjectListenerTest
 */
class ReminderSubjectListener implements EventSubscriberInterface
{
    public function __construct(
        private readonly ?TranslatorInterface $translator = null,
    ) {
    }

    public function __invoke(MessageEvent $event): void
    {
        $message = $event->getMessage();

        if ($message instanceof InvoiceReminderEmail && null === $message->getSubject()) {
            $invoice = $message->getInvoice();
            $invoiceId = $invoice->getInvoiceId();
            $reminderType = $message->getReminderType();

            if ($this->translator instanceof TranslatorInterface) {
                $key = match ($reminderType) {
                    ReminderType::PreDue => 'invoice.reminder.subject.pre_due',
                    ReminderType::Overdue1 => 'invoice.reminder.subject.overdue_1',
                    ReminderType::Overdue7 => 'invoice.reminder.subject.overdue_7',
                    ReminderType::Overdue14 => 'invoice.reminder.subject.overdue_14',
                };

                $subject = $this->translator->trans($key, ['%id%' => $invoiceId], 'email');
            } else {
                $subject = match ($reminderType) {
                    ReminderType::PreDue => 'Upcoming Payment Due: Invoice ' . $invoiceId,
                    ReminderType::Overdue1 => 'Payment Reminder: Invoice ' . $invoiceId,
                    ReminderType::Overdue7 => 'Payment Overdue: Invoice ' . $invoiceId,
                    ReminderType::Overdue14 => sprintf('URGENT: Invoice %s - Immediate Action Required', $invoiceId),
                };
            }

            $message->subject($subject);

            return;
        }

        if ($message instanceof ManualInvoiceReminderEmail && $this->translator instanceof TranslatorInterface && $message->usesDefaultSubject()) {
            $invoiceId = $message->getInvoice()->getInvoiceId();
            $message->subject($this->translator->trans('invoice.payment_request.subject', ['%id%' => $invoiceId], 'email'));
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            MessageEvent::class => '__invoke',
        ];
    }
}
