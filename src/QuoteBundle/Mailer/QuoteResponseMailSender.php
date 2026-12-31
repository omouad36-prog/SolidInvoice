<?php

declare(strict_types=1);

namespace SolidInvoice\QuoteBundle\Mailer;

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Locale\ManualEmailLocale;
use SolidInvoice\QuoteBundle\Email\QuoteEmail;
use SolidInvoice\QuoteBundle\Entity\Quote;
use SolidInvoice\QuoteBundle\Enum\QuoteStatus;
use SolidInvoice\QuoteBundle\Security\QuoteResponseToken;
use SolidInvoice\SettingsBundle\SystemConfig;
use SolidInvoice\UserBundle\Security\SignupOrigin;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Translation\LocaleSwitcher;

final readonly class QuoteResponseMailSender
{
    public function __construct(
        private MailerInterface $mailer,
        private QuoteResponseToken $tokens,
        private SignupOrigin $origin,
        private SystemConfig $settings,
        private EntityManagerInterface $em,
        private LocaleSwitcher $localeSwitcher,
        private ManualEmailLocale $manualLocale,
    ) {
    }

    public function send(Quote $quote): void
    {
        $locale = $this->manualLocale->selected() ?? $this->localeSwitcher->getLocale();
        $locale = $locale === 'en' ? 'en' : 'fr';
        $base = $this->origin->canonical();
        if ($quote->getStatus() === QuoteStatus::Pending && $quote->getClientResponseRevision() === null) {
            $quote->rotateClientResponseRevision();
            $this->em->flush();
        }

        if ($quote->getStatus() !== QuoteStatus::Pending || $base === null || $quote->getUsers()->isEmpty()) {
            $this->mailer->send((new QuoteEmail($quote))->locale($locale));
            return;
        }

        $timezone = $this->settings->get('system/company/timezone') ?? 'America/Toronto';
        $sentTo = [];
        foreach ($quote->getUsers() as $contact) {
            $address = trim((string) $contact->getEmail());
            if (! filter_var($address, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $key = mb_strtolower($address);
            if (isset($sentTo[$key])) {
                continue;
            }
            $token = $this->tokens->issue($quote, $contact, $locale, $timezone);
            $email = (new QuoteEmail($quote))
                ->to(new Address($address, trim($contact->getFirstName() . ' ' . $contact->getLastName())))
                ->locale($locale);
            if ($token !== null) {
                $email->context($email->getContext() + ['response_url' => $base . '/quote-response?lang=' . $locale . '#' . $token]);
            }
            $this->mailer->send($email);
            $sentTo[$key] = true;
        }
        // Keep the business copy, but never give BCC a customer's response capability.
        $bcc = trim((string) $this->settings->get('quote/bcc_address'));
        if (filter_var($bcc, FILTER_VALIDATE_EMAIL) && ! isset($sentTo[mb_strtolower($bcc)])) {
            $this->mailer->send((new QuoteEmail($quote))->to($bcc)->locale($locale));
        }
    }
}
