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

namespace SolidInvoice\CoreBundle\Menu;

use Knp\Menu\ItemInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use SolidInvoice\CoreBundle\Enum\Menu\MenuPriority;
use SolidInvoice\CoreBundle\Feature\UpgradePromptProvider;
use SolidInvoice\SaasBundle\Feature\Feature;
use SolidInvoice\UserBundle\Entity\User;
use SolidWorx\Platform\PlatformBundle\Attributes\Menu\MenuBuilder;
use SolidWorx\Platform\PlatformBundle\Feature\FeatureGate;

class MainMenu
{
    public function __construct(
        private readonly FeatureGate $featureGate,
        private readonly UpgradePromptProvider $upgradePromptProvider,
        #[Autowire('%env(bool:SOLIDINVOICE_ENABLE_DEVELOPER_FEATURES)%')]
        private readonly bool $developerFeaturesEnabled = true,
        #[Autowire('%env(bool:SOLIDINVOICE_PUBLIC_SIGNUP_V1)%')]
        private readonly bool $publicSignupV1 = false,
    ) {
    }

    #[MenuBuilder(name: 'sidebar', priority: MenuPriority::PRIORITY_PRODUCT->value)]
    public function productsSidebar(ItemInterface $menu): void
    {
        self::products($menu);
        $menu->addChild('menu.top.storefront', ['route' => '_storefront_settings', 'extras' => ['icon' => 'building-store']]);
        $menu->addChild('menu.top.storefront_requests', ['route' => '_storefront_inbox', 'extras' => ['icon' => 'mail']]);
    }

    #[MenuBuilder(name: 'sidebar', priority: MenuPriority::PRIORITY_EXPENSE->value)]
    public function expensesSidebar(ItemInterface $menu): void
    {
        $menu->addChild(
            'menu.top.expenses',
            [
                'route' => '_expenses_index',
                'extras' => ['icon' => 'receipt-2'],
            ],
        );
    }

    #[MenuBuilder(name: 'sidebar', priority: MenuPriority::PRIORITY_REPORT->value)]
    public function reportsSidebar(ItemInterface $menu): void
    {
        $menu->addChild(
            'menu.top.reports',
            [
                'route' => '_reports_index',
                'extras' => ['icon' => 'chart-bar'],
            ],
        );
    }

    #[MenuBuilder(name: 'sidebar', priority: MenuPriority::PRIORITY_SYSTEM->value)]
    public function sidebar(ItemInterface $menu): void
    {
        $section = $menu->addChild(
            'menu.top.system',
            [
                'extras' => [
                    'icon' => 'device-laptop',
                ],
            ],
        );

        if ($this->developerFeaturesEnabled) {
            self::integrations($section);
        }
        self::tax($section);
        if ($this->developerFeaturesEnabled) {
            self::api($section);
        }
        if (! $this->publicSignupV1) {
            self::users($section);
        }
        self::settings($section);
        $section->addChild('automation.title', ['route' => '_settings_automation', 'extras' => ['icon' => 'arrows-right-left']]);
        $this->addCustomFields($section);
    }

    public static function products(ItemInterface $item): ItemInterface
    {
        return $item->addChild(
            'menu.top.products',
            [
                'route' => '_products_index',
                'extras' => ['icon' => 'package'],
            ],
        );
    }

    public static function user(ItemInterface $item, User $user): ItemInterface
    {
        $username = $user->getUserIdentifier() . ' <b class="caret"></b>';

        return $item->addChild(
            'user',
            [
                'uri' => '#',
                'allow_safe_labels' => true,
                'label' => $username,
                'extras' => [
                    'safe_label' => true,
                    'icon' => 'user',
                ],
            ],
        );
    }

    public static function profile(ItemInterface $item): ItemInterface
    {
        return $item->addChild(
            'menu.top.profile',
            ['route' => '_profile', 'extras' => ['icon' => 'user']],
        );
    }

    public static function api(ItemInterface $item): ItemInterface
    {
        return $item->addChild(
            'menu.top.api',
            ['route' => '_api_keys_index', 'extras' => ['icon' => 'shield-lock']],
        );
    }

    public static function logout(ItemInterface $item): ItemInterface
    {
        return $item->addChild(
            'menu.top.logout',
            [
                'route' => '_logout',
                'extras' => ['icon' => 'power-off'],
            ],
        );
    }

    public static function system(ItemInterface $item): ItemInterface
    {
        return $item->addChild(
            'menu.top.system',
            [
                'uri' => '#',
                'allow_safe_labels' => true,
                'extras' => [
                    'safe_label' => true,
                    'icon' => 'device-laptop',
                ],
            ],
        );
    }

    public static function settings(ItemInterface $item): ItemInterface
    {
        return $item->addChild(
            'menu.top.settings',
            [
                'route' => '_settings',
                'extras' => ['icon' => 'settings'],
            ],
        );
    }

    public static function integrations(ItemInterface $item): ItemInterface
    {
        return $item->addChild(
            'menu.top.integrations',
            [
                'route' => '_notification_integration',
                'extras' => ['icon' => 'apps'],
            ],
        );
    }

    public static function tax(ItemInterface $item): ItemInterface
    {
        return $item->addChild(
            'menu.top.tax',
            [
                'route' => '_tax_rates',
                'extras' => ['icon' => 'tax'],
            ],
        );
    }

    public static function users(ItemInterface $item): ItemInterface
    {
        return $item->addChild(
            'menu.top.users',
            [
                'route' => '_users_list',
                'extras' => ['icon' => 'users'],
            ],
        );
    }

    public function addCustomFields(ItemInterface $item): ItemInterface
    {
        $extras = ['icon' => 'forms'];

        if (! $this->featureGate->isEnabled(Feature::CustomFields->value)) {
            $planLabel = $this->upgradePromptProvider->menuLabel(Feature::CustomFields->value);

            if ($planLabel !== null) {
                $extras['plan_label'] = $planLabel;
            }
        }

        return $item->addChild(
            'menu.top.custom_fields',
            [
                'route' => '_settings_custom_fields',
                'extras' => $extras,
            ],
        );
    }
}
