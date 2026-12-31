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

namespace SolidInvoice\CoreBundle\Twig\Extension;

use Carbon\Carbon;
use DateTimeInterface;
use Override;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Company\ResolvedHost;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Listener\HostRoutingListener;
use SolidInvoice\CoreBundle\Pdf\Generator;
use SolidInvoice\CoreBundle\SolidInvoiceCoreBundle;
use SolidInvoice\MoneyBundle\Calculator;
use SolidInvoice\SettingsBundle\SystemConfig;
use SolidWorx\Toggler\ToggleInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Uid\Ulid;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;
use Twig\TwigFilter;
use Twig\TwigFunction;
use function implode;

/**
 * @see \SolidInvoice\CoreBundle\Tests\Twig\Extension\GlobalExtensionTest
 */
class GlobalExtension extends AbstractExtension implements GlobalsInterface
{
    private const string DEFAULT_LOGO = 'png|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';

    // ZFacture customer-edition fallback only. Merchant-uploaded images and the
    // upstream SolidInvoice developer-edition asset remain unchanged.
    private const string CUSTOMER_LOGO = 'png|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';

    public function __construct(
        private readonly Calculator $calculator,
        private readonly Generator $pdfGenerator,
        private readonly SystemConfig $systemConfig,
        private readonly RequestStack $requestStack,
        private readonly CompanySelector $companySelector,
        private readonly ?string $installed,
        private readonly ToggleInterface $toggler,
        #[Autowire('%env(bool:SOLIDINVOICE_ENABLE_DEVELOPER_FEATURES)%')]
        private readonly bool $developerFeaturesEnabled = true,
    ) {
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException|ServiceCircularReferenceException|ServiceNotFoundException
     */
    public function getGlobals(): array
    {
        return [
            'query' => $this->getQuery(),
            // Hide the version in SaaS mode: hosted deployments often run dev builds,
            // and exposing "3.1.x-dev" in footers/emails looks unprofessional
            'app_version' => $this->toggler->isActive('saas_enabled') || ! $this->developerFeaturesEnabled ? null : SolidInvoiceCoreBundle::VERSION,
            'app_name' => $this->displayName(),
        ];
    }

    /**
     * @return array<string, string>
     *
     * @throws ServiceCircularReferenceException|ServiceNotFoundException
     */
    protected function getQuery(): array
    {
        $request = $this->requestStack->getCurrentRequest();

        if (! $request instanceof Request) {
            return [];
        }

        $params = array_merge($request->query->all(), $request->attributes->all());

        foreach (array_keys($params) as $key) {
            if (str_starts_with($key, '_')) {
                unset($params[$key]);
            }
        }

        return $params;
    }

    /**
     * @return TwigFilter[]
     */
    #[Override]
    public function getFilters(): array
    {
        return [
            new TwigFilter('percentage', $this->calculator->calculatePercentage(...)),

            new TwigFilter('diff', $this->dateDiff(...)),

            new TwigFilter('md5', 'md5'),

            new TwigFilter('repeat', fn (string $string, int $times): string => str_repeat($string, $times)),
        ];
    }

    /**
     * @return TwigFunction[]
     */
    #[Override]
    public function getFunctions(): array
    {
        return [
            new TwigFunction('icon', $this->displayIcon(...), ['is_safe' => ['html']]),

            new TwigFunction('app_logo', $this->displayAppLogo(...), ['is_safe' => ['html']]),

            new TwigFunction('company_name', function (): string {
                if ($this->companySelector->getCompany() instanceof Ulid) {
                    return $this->systemConfig->get('system/company/company_name') ?? $this->displayName();
                }

                return $this->displayName();
            }),

            new TwigFunction('company_id', $this->companySelector->getCompany(...)),

            new TwigFunction('can_print_pdf', $this->pdfGenerator->canPrintPdf(...)),

            new TwigFunction('is_custom_domain', $this->isCustomDomain(...)),
        ];
    }

    private function displayName(): string
    {
        return $this->developerFeaturesEnabled ? SolidInvoiceCoreBundle::APP_NAME : 'ZFacture';
    }

    public function isCustomDomain(): bool
    {
        $request = $this->requestStack->getMainRequest();
        $resolved = $request?->attributes->get(HostRoutingListener::REQUEST_ATTR);

        return $resolved instanceof ResolvedHost && $resolved->isCustomDomain();
    }

    /**
     * @throws InvalidArgumentException|ServiceCircularReferenceException|ServiceNotFoundException
     */
    public function displayAppLogo(string $width = 'auto', ?Company $company = null, bool $showDefault = false, bool $showOnlyAppIcon = false): string
    {
        $defaultLogo = $this->developerFeaturesEnabled ? self::DEFAULT_LOGO : self::CUSTOMER_LOGO;
        $logo = $showDefault ? $defaultLogo : null;

        if ($this->installed && ! $showOnlyAppIcon) {
            $logo = $this->companySelector->getCompany() instanceof Ulid ? $this->systemConfig->get('system/company/logo', $company) : $defaultLogo;
            $logo ??= $showDefault ? $defaultLogo : null;
        }

        if (null === $logo) {
            return '';
        }

        [$type, $logo] = explode('|', $logo);

        return sprintf(
            '<img src="data:image/%s;base64,%s" class="navbar-brand-image m-2" width="%s"/>',
            htmlspecialchars($type, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($logo, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars((string) $width, ENT_QUOTES, 'UTF-8')
        );
    }

    /**
     * @param list<string> $options
     */
    public function displayIcon(string $iconName, array $options = []): string
    {
        $class = sprintf('fa fa-%s', $iconName);

        if ([] !== $options) {
            $class .= ' ' . implode(' ', $options);
        }

        return sprintf('<i class="%s"></i>', $class);
    }

    /**
     * Returns a human-readable diff for dates.
     */
    public function dateDiff(DateTimeInterface $date): string
    {
        return Carbon::instance($date)->diffForHumans();
    }
}
