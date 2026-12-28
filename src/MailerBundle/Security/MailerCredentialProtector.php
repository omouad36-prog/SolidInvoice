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

namespace SolidInvoice\MailerBundle\Security;

use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use function base64_decode;
use function base64_encode;
use function hash;
use function in_array;
use function is_string;
use function openssl_decrypt;
use function openssl_encrypt;
use function random_bytes;
use function str_starts_with;
use function strlen;
use function substr;

final class MailerCredentialProtector
{
    public const string PREFIX = 'enc:v1:';

    private const string CIPHER = 'aes-256-gcm';
    private const int IV_LENGTH = 12;
    private const int TAG_LENGTH = 16;

    /**
     * @var list<string>
     */
    public const array SECRET_KEYS = [
        'password',
        'key',
        'accessSecret',
        'secret',
        'token',
    ];

    public function __construct(
        #[Autowire('%kernel.secret%')]
        private readonly string $appSecret,
    ) {
    }

    public function isEncrypted(?string $value): bool
    {
        return $value !== null && str_starts_with($value, self::PREFIX);
    }

    public function encrypt(string $plaintext): string
    {
        if ($plaintext === '' || $this->isEncrypted($plaintext)) {
            return $plaintext;
        }

        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $this->deriveKey(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            '',
            self::TAG_LENGTH,
        );

        if ($ciphertext === false || strlen($tag) !== self::TAG_LENGTH) {
            throw new RuntimeException('Unable to encrypt mailer credentials.');
        }

        return self::PREFIX . base64_encode($iv . $tag . $ciphertext);
    }

    public function decrypt(string $stored): string
    {
        if (! $this->isEncrypted($stored)) {
            return $stored;
        }

        $payload = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($payload === false || strlen($payload) < self::IV_LENGTH + self::TAG_LENGTH) {
            throw new RuntimeException('Unable to decode encrypted mailer credentials.');
        }

        $iv = substr($payload, 0, self::IV_LENGTH);
        $tag = substr($payload, self::IV_LENGTH, self::TAG_LENGTH);
        $ciphertext = substr($payload, self::IV_LENGTH + self::TAG_LENGTH);

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::CIPHER,
            $this->deriveKey(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
        );

        if ($plaintext === false) {
            throw new RuntimeException('Unable to decrypt mailer credentials.');
        }

        return $plaintext;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    public function encryptConfig(array $config): array
    {
        foreach ($config as $field => $value) {
            if (is_string($field) && in_array($field, self::SECRET_KEYS, true) && is_string($value) && $value !== '') {
                $config[$field] = $this->encrypt($value);
            }
        }

        return $config;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    public function decryptConfig(array $config): array
    {
        foreach ($config as $field => $value) {
            if (is_string($field) && in_array($field, self::SECRET_KEYS, true) && is_string($value) && $value !== '') {
                $config[$field] = $this->decrypt($value);
            }
        }

        return $config;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    public function maskConfigForForm(array $config): array
    {
        foreach (self::SECRET_KEYS as $secretKey) {
            if (array_key_exists($secretKey, $config)) {
                $config[$secretKey] = '';
            }
        }

        return $config;
    }

    private function deriveKey(): string
    {
        return hash('sha256', 'solidinvoice:mailer-credentials:v1:' . $this->appSecret, true);
    }
}
