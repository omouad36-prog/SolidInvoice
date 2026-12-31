<?php

declare(strict_types=1);

namespace SolidInvoice\CoreBundle\Tests\Menu;

use Knp\Menu\MenuFactory;
use SolidInvoice\CoreBundle\Menu\MainMenu;
use SolidInvoice\PaymentBundle\Gateway\GatewayMetadataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class StorefrontMenuIconTest extends KernelTestCase
{
    public function testNewMenuAndHostedCardIconsExistInProductionBundle(): void
    {
        self::bootKernel();
        $menu = (new MenuFactory())->createItem('root');
        self::getContainer()->get(MainMenu::class)->productsSidebar($menu);
        $icons = [];
        foreach (['menu.top.storefront', 'menu.top.storefront_requests'] as $key) {
            $child = $menu->getChild($key);
            self::assertNotNull($child, $key);
            $icons[] = 'tabler:' . $child->getExtra('icon');
        }
        $icons[] = (new GatewayMetadataProvider())->icon('hosted_card');

        $root = self::getContainer()->getParameter('kernel.project_dir') . '/assets/icons/';
        foreach ($icons as $icon) {
            self::assertMatchesRegularExpression('/^tabler:[a-z0-9-]+$/D', $icon);
            $asset = $root . str_replace(':', '/', $icon) . '.svg';
            // Test-mode UX icon fallback can hide a missing production asset.
            self::assertFileExists($asset, 'Bundled production icon missing: ' . $icon);
            self::assertGreaterThan(0, filesize($asset));
        }
    }
}
