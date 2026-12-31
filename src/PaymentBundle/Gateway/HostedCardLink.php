<?php

declare(strict_types=1);

namespace SolidInvoice\PaymentBundle\Gateway;

/**
 * Accept only known hosted checkout destinations, never arbitrary redirects or
 * payment credentials. Account ownership and variable CAD amount/invoice
 * reference configuration remain the merchant's explicit responsibility.
 */
final class HostedCardLink
{
    public static function validate(?string $provider, mixed $url): ?string
    {
        if (! is_string($url) || strlen($url) > 512 || ! preg_match('~\Ahttps://[A-Za-z0-9.-]+(?:/[A-Za-z0-9_-]+)*/?\z~D', $url)) {
            return null;
        }

        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['host']) || isset($parts['user'], $parts['pass']) || isset($parts['port']) || isset($parts['query']) || isset($parts['fragment'])) {
            return null;
        }

        $host = strtolower($parts['host']);
        $path = $parts['path'] ?? '';
        $allowed = match ($provider) {
            // Helcim provides merchant-hosted pages under its helcim.app domain.
            'helcim' => preg_match('~\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.helcim\.app\z~D', $host) === 1
                && ! in_array(explode('.', $host)[0], ['api', 'admin', 'dashboard', 'www'], true)
                && ! preg_match('~(?:^|/)(?:api|redirect|oauth|login|logout|js|admin)(?:/|$)~i', $path),
            'stripe' => $host === 'buy.stripe.com' && preg_match('~\A/[A-Za-z0-9]{6,128}/?\z~D', $path) === 1,
            'square' => $host === 'square.link' && preg_match('~\A/u/[A-Za-z0-9]{6,128}/?\z~D', $path) === 1,
            default => false,
        };

        return $allowed ? $url : null;
    }
}
