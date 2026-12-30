<?php

declare(strict_types=1);

namespace SolidInvoice\UserBundle\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class PublicSignupToken
{
    public function __construct(#[Autowire('%kernel.secret%')] private string $secret)
    {
    }

    public function issue(string $email, string $company, string $locale): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $data = json_encode(['email' => $email, 'company' => $company, 'locale' => $locale, 'exp' => time() + 1800], JSON_THROW_ON_ERROR);
        $ciphertext = openssl_encrypt($data, 'aes-256-gcm', hash('sha256', 'zfacture-signup-v1:' . $this->secret, true), OPENSSL_RAW_DATA, $nonce, $tag);
        if ($ciphertext === false) {
            throw new \RuntimeException('Unable to issue signup token.');
        }

        return rtrim(strtr(base64_encode($nonce . $tag . $ciphertext), '+/', '-_'), '=');
    }

    /** @return array{email: string, company: string, locale: string, exp: int}|null */
    public function verify(string $token): ?array
    {
        if (strlen($token) > 2048 || ! preg_match('/^[A-Za-z0-9_-]+$/D', $token)) {
            return null;
        }
        $raw = base64_decode(strtr($token, '-_', '+/'), true);
        if ($raw === false || strlen($raw) <= 28) {
            return null;
        }
        $data = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', hash('sha256', 'zfacture-signup-v1:' . $this->secret, true), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        if ($data === false) {
            return null;
        }
        $payload = json_decode($data, true);
        if (! is_array($payload) || ! is_string($payload['email'] ?? null) || ! is_string($payload['company'] ?? null)
            || ! in_array($payload['locale'] ?? null, ['fr', 'en'], true) || ! is_int($payload['exp'] ?? null)
            || $payload['exp'] <= time()) {
            return null;
        }

        return $payload;
    }
}
