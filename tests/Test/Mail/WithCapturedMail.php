<?php

declare(strict_types=1);

/*
 * This file is part of SolidInvoice project.
 * (c) Pierre du Plessis <open-source@solidworx.co>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace SolidInvoice\Test\Mail;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

trait WithCapturedMail
{
    /** @var array<string, array{server: mixed, env: mixed, serverExists: bool, envExists: bool}> */
    private array $mailEnv = [];

    #[Before(priority: 100)]
    protected function configureCapturedMail(): void
    {
        static::ensureKernelShutdown();

        foreach ([
            'SOLIDINVOICE_CENTRALIZED_EMAIL' => '1',
            'SOLIDINVOICE_MAILER_DSN' => 'test-capture://localhost',
            'SOLIDINVOICE_MAILER_SENDER' => 'ZFacture Test <billing@example.test>',
            'SOLIDINVOICE_PLATFORM_SUPPORT_EMAIL' => 'ZFacture Test <support@example.test>',
            'SOLIDINVOICE_SENDER_VERIFIED' => '1',
        ] as $key => $value) {
            $this->mailEnv[$key] = [
                'server' => $_SERVER[$key] ?? null,
                'env' => $_ENV[$key] ?? null,
                'serverExists' => array_key_exists($key, $_SERVER),
                'envExists' => array_key_exists($key, $_ENV),
            ];
            $_SERVER[$key] = $_ENV[$key] = $value;
        }
    }

    #[After]
    protected function restoreCapturedMailEnvironment(): void
    {
        foreach ($this->mailEnv as $key => $previous) {
            if ($previous['serverExists']) {
                $_SERVER[$key] = $previous['server'];
            } else {
                unset($_SERVER[$key]);
            }
            if ($previous['envExists']) {
                $_ENV[$key] = $previous['env'];
            } else {
                unset($_ENV[$key]);
            }
        }
        $this->mailEnv = [];
    }
}
