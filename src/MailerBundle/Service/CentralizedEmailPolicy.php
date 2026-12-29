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

namespace SolidInvoice\MailerBundle\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\Address;
use Throwable;
use function in_array;
use function mb_substr;
use function preg_replace;
use function str_ends_with;
use function str_starts_with;
use function strtolower;
use function trim;

final readonly class CentralizedEmailPolicy
{
    public const string PLATFORM_BRAND = 'ZFacture';

    /**
     * @var list<string>
     */
    public const array PROTECTED_SETTING_KEYS = [
        'email/from_address',
        'email/from_name',
        'email/sending_options/provider',
    ];

    public function __construct(
        #[Autowire('%env(SOLIDINVOICE_CENTRALIZED_EMAIL)%')]
        private string $centralizedEmail = '1',
        #[Autowire('%env(SOLIDINVOICE_MAILER_SENDER)%')]
        private string $centralSender = 'ZFacture <factures@zfacture.ca>',
        #[Autowire('%env(SOLIDINVOICE_PLATFORM_SUPPORT_EMAIL)%')]
        private string $platformSupportSender = 'ZFacture <support@zfacture.ca>',
        #[Autowire('%env(SOLIDINVOICE_SENDER_VERIFIED)%')]
        private string $senderVerified = '0',
        #[Autowire('%env(SOLIDINVOICE_MAILER_DSN)%')]
        private string $mailerDsn = 'null://null',
    ) {
    }

    public function isCentralized(): bool
    {
        return self::isTruthy($this->centralizedEmail);
    }

    public function isSenderDomainVerified(): bool
    {
        return self::isTruthy($this->senderVerified);
    }

    public function isTransportConfigured(): bool
    {
        $dsn = strtolower(trim($this->mailerDsn));

        return $dsn !== '' && ! str_starts_with($dsn, 'null://');
    }

    public function isReadyToSend(): bool
    {
        if (! $this->isTransportConfigured()) {
            return false;
        }

        if ($this->isCentralized() && ! $this->isSenderDomainVerified()) {
            return false;
        }

        return true;
    }

    public function getBlockingReasonKey(): ?string
    {
        if (! $this->isTransportConfigured()) {
            return 'email.delivery.error.transport_not_configured';
        }

        if ($this->isCentralized() && ! $this->isSenderDomainVerified()) {
            return 'email.delivery.error.sender_unverified';
        }

        return null;
    }

    public function getCentralSenderAddress(): string
    {
        try {
            $parsed = Address::create(trim($this->centralSender));
            if ($parsed->getAddress() !== '') {
                return $parsed->getAddress();
            }
        } catch (Throwable) {
            // Fall through to safe default
        }

        return 'factures@zfacture.ca';
    }

    public function formatCompanyFrom(string $companyName): Address
    {
        $cleanName = trim((string) preg_replace('/[\r\n]+/', ' ', $companyName));
        if ($cleanName === '') {
            $displayName = self::PLATFORM_BRAND;
        } elseif (str_ends_with(strtolower($cleanName), ' via ' . strtolower(self::PLATFORM_BRAND))) {
            $displayName = $cleanName;
        } else {
            $displayName = $cleanName . ' via ' . self::PLATFORM_BRAND;
        }

        return new Address($this->getCentralSenderAddress(), $displayName);
    }

    public function getPlatformSupportSender(): Address
    {
        try {
            $parsed = Address::create(trim($this->platformSupportSender));
            if ($parsed->getAddress() !== '') {
                return new Address(
                    $parsed->getAddress(),
                    $parsed->getName() !== '' ? $parsed->getName() : self::PLATFORM_BRAND
                );
            }
        } catch (Throwable) {
            // Fall through to safe default
        }

        return new Address('support@zfacture.ca', self::PLATFORM_BRAND);
    }

    public function isProtectedSettingKey(string $key): bool
    {
        return $this->isCentralized() && in_array($key, self::PROTECTED_SETTING_KEYS, true);
    }

    public function sanitizeError(string $message): string
    {
        $sanitized = preg_replace('/[\r\n]+/', ' ', trim($message)) ?? '';

        // Redact credentials embedded in URIs/DSNs (e.g. smtp://user:pass@host or smtp://token@host)
        $sanitized = preg_replace('#([a-z][a-z0-9+.-]*://)([^/\s@:]+):([^/\s@]+)@#i', '$1***:***@', $sanitized) ?? $sanitized;
        $sanitized = preg_replace('#([a-z][a-z0-9+.-]*://)(?!\*\*\*:\*\*\*@)([^/\s@]+)@#i', '$1***@', $sanitized) ?? $sanitized;

        // Redact Bearer/Basic tokens and SMTP AUTH payloads before generic key=value matching
        $sanitized = preg_replace('/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/-]+=*/i', '$1 [REDACTED]', $sanitized) ?? $sanitized;
        $sanitized = preg_replace('/\bAUTH\s+(PLAIN|LOGIN|CRAM-MD5)\s+[^\s]+/i', 'AUTH $1 [REDACTED]', $sanitized) ?? $sanitized;

        // Redact explicit key=value or header secrets
        $sanitized = preg_replace('/\b(password|passwd|pass|secret|api[_-]?key|token|auth(?:orization)?)\s*([:=])\s*(?!\[REDACTED\])([^\s,;]+)/i', '$1$2[REDACTED]', $sanitized) ?? $sanitized;

        if ($sanitized === '') {
            return 'Transport error';
        }

        return mb_substr($sanitized, 0, 240);
    }

    private static function isTruthy(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
    }
}
