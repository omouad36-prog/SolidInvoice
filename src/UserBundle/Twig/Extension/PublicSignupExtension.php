<?php

declare(strict_types=1);

namespace SolidInvoice\UserBundle\Twig\Extension;

use SolidInvoice\MailerBundle\Service\CentralizedEmailPolicy;
use SolidInvoice\UserBundle\Security\SignupOrigin;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class PublicSignupExtension extends AbstractExtension
{
    public function __construct(
        private readonly SignupOrigin $origin,
        private readonly CentralizedEmailPolicy $mailPolicy,
        #[Autowire('%env(bool:SOLIDINVOICE_PUBLIC_SIGNUP_V1)%')] private readonly bool $enabled,
        #[Autowire('%env(bool:SOLIDINVOICE_COMMERCIAL_ACCESS_ENFORCEMENT)%')] private readonly bool $enforcement,
        #[Autowire('%env(bool:SOLIDINVOICE_ENABLE_DEVELOPER_FEATURES)%')] private readonly bool $developerEdition,
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('public_signup_link_available', $this->available(...))];
    }

    public function available(): bool
    {
        if (! $this->enabled) {
            return $this->developerEdition;
        }
        return $this->enforcement && $this->origin->canonical() !== null && $this->mailPolicy->isReadyToSend();
    }
}
