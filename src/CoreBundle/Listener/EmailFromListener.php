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

namespace SolidInvoice\CoreBundle\Listener;

use SolidInvoice\CoreBundle\Company\CompanySelectorInterface;
use SolidInvoice\MailerBundle\Service\CentralizedEmailPolicy;
use SolidInvoice\SettingsBundle\SystemConfig;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Uid\Ulid;
use function assert;
use function filter_var;
use function trim;
use const FILTER_VALIDATE_EMAIL;

/**
 * @see \SolidInvoice\CoreBundle\Tests\Listener\EmailFromListenerTest
 */
final readonly class EmailFromListener implements EventSubscriberInterface
{
    public function __construct(
        private SystemConfig $config,
        private TokenStorageInterface $tokenStorage,
        private CompanySelectorInterface $companySelector,
        #[Autowire(env: 'SOLIDINVOICE_MAILER_SENDER')]
        private string $defaultSender,
        private ?CentralizedEmailPolicy $centralizedEmailPolicy = null,
    ) {
    }

    public function __invoke(MessageEvent $event): void
    {
        $message = $event->getMessage();

        if (! $message instanceof Email) {
            return;
        }

        if ($this->centralizedEmailPolicy?->isCentralized() === true) {
            $this->applyCentralizedPolicy($event, $message);

            return;
        }

        // Without a company (e.g. the 2FA code mail sent mid-login) the company
        // settings can't be resolved, so send from the system sender instead.
        if (! $this->companySelector->getCompany() instanceof Ulid) {
            $from = Address::create($this->defaultSender);
            $message->from($from);
            $event->getEnvelope()->setSender($from);
            $message->getHeaders()->remove('Sender');

            return;
        }

        $fromAddress = (string) $this->config->get('email/from_address');

        if ('' !== $fromAddress) {
            $fromName = (string) $this->config->get('email/from_name');
            $from = new Address($fromAddress, $fromName);
            $message->from($from);
            $event->getEnvelope()->setSender($from);
            $message->getHeaders()->remove('Sender');
        } else {
            $token = $this->tokenStorage->getToken();

            if ($token instanceof TokenInterface) {
                /** @var User $user */
                $user = $token->getUser();
                $from = Address::create($user->getEmail());
                $message->from($from);
                $event->getEnvelope()->setSender($from);
                $message->getHeaders()->remove('Sender');
            }
        }
    }

    private function applyCentralizedPolicy(MessageEvent $event, Email $message): void
    {
        assert($this->centralizedEmailPolicy instanceof CentralizedEmailPolicy);

        // Platform-level messages (password recovery, 2FA, platform onboarding) have no company scope.
        if (! $this->companySelector->getCompany() instanceof Ulid) {
            $supportSender = $this->centralizedEmailPolicy->getPlatformSupportSender();
            $message->from($supportSender);
            $event->getEnvelope()->setSender($supportSender);
            $message->getHeaders()->remove('Sender');

            if ([] === $message->getReplyTo()) {
                $message->replyTo($supportSender);
            }

            return;
        }

        $companyName = trim((string) ($this->config->get('system/company/company_name') ?? ''));
        $from = $this->centralizedEmailPolicy->formatCompanyFrom($companyName);

        $message->from($from);
        $event->getEnvelope()->setSender($from);
        $message->getHeaders()->remove('Sender');

        $replyTo = trim((string) ($this->config->get('email/reply_to') ?? ''));
        if ($replyTo === '' || filter_var($replyTo, FILTER_VALIDATE_EMAIL) === false) {
            $replyTo = trim((string) ($this->config->get('system/company/contact_details/email') ?? ''));
        }

        if ($replyTo !== '' && filter_var($replyTo, FILTER_VALIDATE_EMAIL) !== false) {
            $message->replyTo(new Address($replyTo, $companyName));
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [
            MessageEvent::class => ['__invoke', -256],
        ];
    }
}
