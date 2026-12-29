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

namespace SolidInvoice\SettingsBundle\Action;

use SolidInvoice\MailerBundle\Factory\MailerConfigFactory;
use SolidInvoice\SettingsBundle\SystemConfig;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;
use function filter_var;
use function json_decode;
use function str_starts_with;
use function strtolower;
use function trim;
use const FILTER_VALIDATE_EMAIL;

final class SendTestEmail extends AbstractController
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly SystemConfig $systemConfig,
        private readonly TranslatorInterface $translator,
        #[Autowire('%env(SOLIDINVOICE_MAILER_DSN)%')]
        private readonly string $fallbackMailerDsn = 'null://null',
        #[Autowire(service: 'mailer.transport_factory')]
        private readonly ?object $mailerTransportFactory = null,
    ) {
    }

    public function __invoke(Request $request): RedirectResponse
    {
        if (! $this->isCsrfTokenValid('settings_send_test_email', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'settings.page.email.test.invalid_csrf');

            return $this->redirectToRoute('_settings', ['section' => 'email']);
        }

        $recipient = trim((string) $request->request->get('recipient_email', ''));
        if ($recipient === '' || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            $this->addFlash('danger', 'settings.page.email.test.invalid_recipient');

            return $this->redirectToRoute('_settings', ['section' => 'email']);
        }

        if ($this->isUsingNullTransport()) {
            $this->addFlash('warning', 'settings.page.email.test.null_transport');

            return $this->redirectToRoute('_settings', ['section' => 'email']);
        }

        $companyName = trim((string) ($this->systemConfig->get('system/company/company_name') ?? 'SolidInvoice'));
        $fromAddress = trim((string) ($this->systemConfig->get('email/from_address') ?? ''));
        $fromName = trim((string) ($this->systemConfig->get('email/from_name') ?? $companyName));

        $subject = $this->translator->trans('test_email.subject', ['%company%' => $companyName], 'email');
        $bodyText = $this->translator->trans('test_email.body', ['%company%' => $companyName], 'email');

        $email = (new Email())
            ->to($recipient)
            ->subject($subject)
            ->text($bodyText)
            ->html('<p>' . nl2br(htmlspecialchars($bodyText, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</p>');

        if ($fromAddress !== '' && filter_var($fromAddress, FILTER_VALIDATE_EMAIL) !== false) {
            $email->from(new Address($fromAddress, $fromName !== '' ? $fromName : $companyName));
        }

        try {
            $this->mailer->send($email);
            $this->addFlash('success', $this->translator->trans('settings.page.email.test.sent', ['%email%' => $recipient]));
        } catch (Throwable $e) {
            $this->addFlash('danger', $this->translator->trans('settings.page.email.test.failed', ['%error%' => $e->getMessage()]));
        }

        return $this->redirectToRoute('_settings', ['section' => 'email']);
    }

    private function isUsingNullTransport(): bool
    {
        $rawProviderConfig = trim((string) ($this->systemConfig->get(MailerConfigFactory::CONFIG_KEY) ?? ''));
        $hasCompanyProvider = false;
        if ($rawProviderConfig !== '') {
            $decoded = json_decode($rawProviderConfig, true);
            $hasCompanyProvider = is_array($decoded) && trim((string) ($decoded['provider'] ?? '')) !== '';
        }

        if (! $hasCompanyProvider) {
            $dsn = strtolower(trim($this->fallbackMailerDsn));
            if ($dsn === '' || str_starts_with($dsn, 'null://')) {
                return true;
            }
        }

        if ($this->mailerTransportFactory instanceof MailerConfigFactory) {
            try {
                $resolved = $this->mailerTransportFactory->resolve([$this->fallbackMailerDsn]);
                if ($resolved instanceof NullTransport || str_starts_with(strtolower((string) $resolved), 'null://')) {
                    return true;
                }
            } catch (Throwable) {
                // Invalid company transport config will surface clearly during send().
            }
        }

        return false;
    }
}
