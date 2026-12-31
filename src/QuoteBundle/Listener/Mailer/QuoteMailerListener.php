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

namespace SolidInvoice\QuoteBundle\Listener\Mailer;

use Psr\Log\LoggerInterface;
use SolidInvoice\CoreBundle\Traits\FlashErrorTrait;
use SolidInvoice\CoreBundle\Locale\ManualEmailLocale;
use SolidInvoice\QuoteBundle\Email\QuoteEmail;
use SolidInvoice\QuoteBundle\Event\QuoteEvent;
use SolidInvoice\QuoteBundle\Event\QuoteEvents;
use SolidInvoice\QuoteBundle\Mailer\QuoteResponseMailSender;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;

/**
 * @see \SolidInvoice\QuoteBundle\Tests\Listener\Mailer\QuoteMailerListenerTest
 */
class QuoteMailerListener implements EventSubscriberInterface
{
    use FlashErrorTrait;

    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
        private readonly RequestStack $requestStack,
        private readonly ?ManualEmailLocale $manualEmailLocale = null,
        private readonly ?QuoteResponseMailSender $responseMailer = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            QuoteEvents::QUOTE_POST_SEND => 'onQuoteSend',
        ];
    }

    public function onQuoteSend(QuoteEvent $event): void
    {
        try {
            if ($this->responseMailer !== null) {
                $this->responseMailer->send($event->getQuote());
                return;
            }
            $email = new QuoteEmail($event->getQuote());
            if (($locale = $this->manualEmailLocale?->selected()) !== null) {
                $email->locale($locale);
            }
            $this->mailer->send($email);
        } catch (TransportExceptionInterface $e) {
            $this->logger->error('Failed to send quote email: ' . $e->getMessage(), [
                'exception' => $e,
            ]);

            $this->addFlashError('quote.email.send_failed');
        }
    }
}
