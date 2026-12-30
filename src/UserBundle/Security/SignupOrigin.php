<?php

declare(strict_types=1);

namespace SolidInvoice\UserBundle\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class SignupOrigin
{
    public function __construct(
        #[Autowire('%env(SOLIDINVOICE_APPLICATION_URL)%')] private string $applicationUrl,
        #[Autowire('%kernel.environment%')] private string $environment,
    ) {
    }

    public function canonical(): ?string
    {
        $base = rtrim($this->applicationUrl, '/');
        $parts = parse_url($base);
        if (is_array($parts) && isset($parts['host']) && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['query']) && ! isset($parts['fragment'])
            && (($parts['scheme'] ?? '') === 'https' || ($this->environment === 'test' && ($parts['scheme'] ?? '') === 'http'))
            && ($parts['path'] ?? '') === '') {
            return $base;
        }
        return $this->environment === 'test' && $base === '' ? 'http://localhost' : null;
    }
}
