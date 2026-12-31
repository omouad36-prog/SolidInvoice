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

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

return App::config([
    'framework' => [
        'rate_limiter' => [
            'limiters' => [
                'zfacture_quote_response_ip' => ['policy' => 'sliding_window', 'limit' => 60, 'interval' => '1 hour'],
                'zfacture_quote_response_token' => ['policy' => 'sliding_window', 'limit' => 12, 'interval' => '30 minutes'],
                'zfacture_signup_ip' => ['policy' => 'sliding_window', 'limit' => 10, 'interval' => '1 hour'],
                'zfacture_signup_email' => ['policy' => 'sliding_window', 'limit' => 3, 'interval' => '1 hour'],
                'zfacture_verify_ip' => ['policy' => 'sliding_window', 'limit' => 60, 'interval' => '1 hour', 'cache_pool' => 'cache.zfacture_verify'],
                'zfacture_storefront_ip' => ['policy' => 'sliding_window', 'limit' => 30, 'interval' => '1 hour', 'cache_pool' => 'cache.zfacture_storefront'],
                'zfacture_storefront_email' => ['policy' => 'sliding_window', 'limit' => 6, 'interval' => '1 hour', 'cache_pool' => 'cache.zfacture_storefront'],
                'zfacture_verify_token' => ['policy' => 'sliding_window', 'limit' => 12, 'interval' => '30 minutes', 'cache_pool' => 'cache.zfacture_verify'],
                'zfacture_password_recover_ip' => ['policy' => 'sliding_window', 'limit' => 60, 'interval' => '1 hour', 'cache_pool' => 'cache.zfacture_verify'],
                'zfacture_password_recover_token' => ['policy' => 'sliding_window', 'limit' => 12, 'interval' => '30 minutes', 'cache_pool' => 'cache.zfacture_verify'],
                'api_global' => [
                    'policy' => 'sliding_window',
                    'limit' => 300,
                    'interval' => '1 minute',
                ],
                'mcp_oauth_register' => [
                    'policy' => 'fixed_window',
                    'limit' => 60,
                    'interval' => '1 hour',
                ],
            ],
        ],
    ],
]);
