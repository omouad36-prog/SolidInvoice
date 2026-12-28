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

namespace SolidInvoice\CoreBundle\Security;

use SolidInvoice\UserBundle\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\User\UserInterface;
use function array_filter;
use function array_map;
use function explode;
use function in_array;
use function strtolower;
use function trim;

/**
 * Separates platform-owner permissions from company administrator permissions.
 *
 * Platform owners are identified either by an explicit ROLE_PLATFORM_OWNER /
 * ROLE_SUPER_ADMIN role or by email allowlist in SOLIDINVOICE_PLATFORM_OWNERS.
 */
final readonly class PlatformOwnerChecker
{
    /** @var list<string> */
    private array $ownerEmails;

    public function __construct(
        #[Autowire('%env(SOLIDINVOICE_PLATFORM_OWNERS)%')]
        string $platformOwners = '',
    ) {
        $this->ownerEmails = array_values(array_filter(array_map(
            static fn (string $email): string => strtolower(trim($email)),
            explode(',', $platformOwners),
        )));
    }

    public function isPlatformOwner(?UserInterface $user): bool
    {
        if (! $user instanceof UserInterface) {
            return false;
        }

        $roles = $user->getRoles();
        if (in_array('ROLE_PLATFORM_OWNER', $roles, true) || in_array('ROLE_SUPER_ADMIN', $roles, true)) {
            return true;
        }

        if ($this->ownerEmails === []) {
            return false;
        }

        $email = $user instanceof User ? $user->getEmail() : $user->getUserIdentifier();

        return $email !== '' && in_array(strtolower(trim($email)), $this->ownerEmails, true);
    }
}
