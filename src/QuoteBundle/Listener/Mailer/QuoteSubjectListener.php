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

use SolidInvoice\QuoteBundle\Email\QuoteEmail;
use SolidInvoice\SettingsBundle\SystemConfig;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Contracts\Translation\TranslatorInterface;

class QuoteSubjectListener implements EventSubscriberInterface
{
    public function __construct(
        private readonly SystemConfig $config,
        private readonly ?TranslatorInterface $translator = null,
    ) {
    }

    public function __invoke(MessageEvent $event): void
    {
        /** @var QuoteEmail $message */
        $message = $event->getMessage();

        if ($message instanceof QuoteEmail && null === $message->getSubject()) {
            $id = (string) $message->getQuote()->getQuoteId();
            $subject = (string) $this->config->get('quote/email_subject');
            if ($this->translator !== null && ($subject === '' || $subject === 'New Quotation - #{id}')) {
                $subject = $this->translator->trans('quote.title', ['%id%' => $id], 'email', $message->getLocale());
            }
            $message->subject(\str_replace('{id}', $id, $subject));
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            MessageEvent::class => '__invoke',
        ];
    }
}
