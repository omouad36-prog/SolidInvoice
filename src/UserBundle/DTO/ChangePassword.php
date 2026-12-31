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

namespace SolidInvoice\UserBundle\DTO;

use SolidInvoice\UserBundle\Security\NewPasswordPolicy;
use Symfony\Component\Security\Core\Validator\Constraints\UserPassword;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotCompromisedPassword;

/**
 * @see \SolidInvoice\UserBundle\Tests\DTO\ChangePasswordTest
 */
final class ChangePassword
{
    #[NotBlank]
    #[UserPassword]
    public ?string $currentPassword = null;

    #[Callback(callback: [NewPasswordPolicy::class, 'validate'])]
    #[NotCompromisedPassword(
        message: 'user.password.compromised'
    )]
    public ?string $plainPassword = null;
}
