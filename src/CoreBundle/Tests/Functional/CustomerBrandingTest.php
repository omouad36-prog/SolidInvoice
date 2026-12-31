<?php

declare(strict_types=1);

namespace SolidInvoice\CoreBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\Group;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Pdf\Generator;
use SolidInvoice\CoreBundle\Twig\Extension\GlobalExtension;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\MoneyBundle\Calculator;
use SolidInvoice\SettingsBundle\SystemConfig;
use SolidWorx\Toggler\ToggleInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\RequestStack;

#[Group('functional')]
final class CustomerBrandingTest extends KernelTestCase
{
    use EnsureApplicationInstalled;

    private const string MERCHANT_LOGO = 'png|iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=';

    public function testCustomerBrandDoesNotReplaceConfiguredMerchantLogoOrName(): void
    {
        $selector = self::getContainer()->get(CompanySelector::class);
        $selector->switchCompany($this->company->getId());
        $config = self::getContainer()->get(SystemConfig::class);
        $config->set('system/company/logo', self::MERCHANT_LOGO);
        $config->set('system/company/company_name', 'Synthetic configured merchant');

        $customer = $this->extension($config, $selector, false);
        $upstream = $this->extension($config, $selector, true);
        $expected = str_replace('png|', 'data:image/png;base64,', self::MERCHANT_LOGO);

        foreach ([$customer, $upstream] as $extension) {
            self::assertStringContainsString($expected, $extension->displayAppLogo(showDefault: true));
            self::assertStringContainsString($expected, $extension->displayAppLogo(showDefault: false));
            self::assertStringNotContainsString($expected, $extension->displayAppLogo(showDefault: true, showOnlyAppIcon: true));
            $name = array_find($extension->getFunctions(), static fn ($function): bool => $function->getName() === 'company_name');
            self::assertNotNull($name);
            self::assertSame('Synthetic configured merchant', ($name->getCallable())());
        }

        self::assertSame($upstream->displayAppLogo(showDefault: true), $customer->displayAppLogo(showDefault: true));
        self::assertNotSame($upstream->displayAppLogo(showDefault: true, showOnlyAppIcon: true), $customer->displayAppLogo(showDefault: true, showOnlyAppIcon: true));
        self::assertSame(self::MERCHANT_LOGO, $config->get('system/company/logo'));
    }

    private function extension(SystemConfig $config, CompanySelector $selector, bool $developerFeaturesEnabled): GlobalExtension
    {
        return new GlobalExtension(
            new Calculator(),
            $this->createStub(Generator::class),
            $config,
            new RequestStack(),
            $selector,
            'default',
            $this->createStub(ToggleInterface::class),
            $developerFeaturesEnabled,
        );
    }
}
