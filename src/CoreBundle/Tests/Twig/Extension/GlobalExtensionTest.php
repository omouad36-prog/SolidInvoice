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

namespace SolidInvoice\CoreBundle\Tests\Twig\Extension;

use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Pdf\Generator;
use SolidInvoice\CoreBundle\SolidInvoiceCoreBundle;
use SolidInvoice\CoreBundle\Twig\Extension\GlobalExtension;
use SolidInvoice\MoneyBundle\Calculator;
use SolidInvoice\SettingsBundle\SystemConfig;
use SolidWorx\Toggler\ToggleInterface;
use Symfony\Component\HttpFoundation\RequestStack;

final class GlobalExtensionTest extends TestCase
{
    public function testAppVersionIsExposedWhenNotInSaasMode(): void
    {
        $globals = $this->createExtension(saasEnabled: false)->getGlobals();

        self::assertSame(SolidInvoiceCoreBundle::VERSION, $globals['app_version']);
    }

    public function testAppVersionIsHiddenInSaasMode(): void
    {
        $globals = $this->createExtension(saasEnabled: true)->getGlobals();

        self::assertNull($globals['app_version']);
    }

    public function testDisplayBrandAndDefaultIconAreScopedToCustomerEdition(): void
    {
        $customer = $this->createExtension(saasEnabled: false, developerFeaturesEnabled: false);
        $upstream = $this->createExtension(saasEnabled: false, developerFeaturesEnabled: true);

        $customerGlobals = $customer->getGlobals();
        self::assertSame('ZFacture', $customerGlobals['app_name']);
        self::assertNull($customerGlobals['app_version']);
        self::assertSame(SolidInvoiceCoreBundle::APP_NAME, $upstream->getGlobals()['app_name']);

        $customerLogo = $customer->displayAppLogo(showDefault: true, showOnlyAppIcon: true);
        $upstreamLogo = $upstream->displayAppLogo(showDefault: true, showOnlyAppIcon: true);
        self::assertStringContainsString('data:image/png;base64,', $customerLogo);
        self::assertStringContainsString('data:image/png;base64,', $upstreamLogo);
        self::assertNotSame($upstreamLogo, $customerLogo);
        self::assertMatchesRegularExpression('/src="data:image\/png;base64,([A-Za-z0-9+\/=]+)"/', $customerLogo);
        preg_match('/src="data:image\/png;base64,([A-Za-z0-9+\/=]+)"/', $customerLogo, $matches);
        $bytes = base64_decode($matches[1], true);
        self::assertIsString($bytes);
        $dimensions = getimagesizefromstring($bytes);
        self::assertIsArray($dimensions);
        self::assertSame(72, $dimensions[0]);
        self::assertSame(72, $dimensions[1]);
    }

    private function createExtension(bool $saasEnabled, bool $developerFeaturesEnabled = true): GlobalExtension
    {
        $toggler = $this->createMock(ToggleInterface::class);
        $toggler
            ->expects(self::once())
            ->method('isActive')
            ->with('saas_enabled')
            ->willReturn($saasEnabled);

        return new GlobalExtension(
            new Calculator(),
            $this->createStub(Generator::class),
            $this->createStub(SystemConfig::class),
            new RequestStack(),
            new CompanySelector($this->createStub(ManagerRegistry::class)),
            'default',
            $toggler,
            $developerFeaturesEnabled,
        );
    }
}
