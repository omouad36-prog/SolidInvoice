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

namespace SolidInvoice\CoreBundle\Doctrine\EventListener;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Events;
use SolidWorx\Platform\PlatformBundle\Entity\Invitation;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Demotes SolidWorx Platform's concrete {@see Invitation} entity when platform multi-tenancy
 * is disabled, mirroring {@see \SolidWorx\Platform\PlatformBundle\Doctrine\EventListener\DefaultEntityMappingListener}.
 *
 * Without this, `platform_tenant_invitation` stays mapped as a concrete table with a foreign key
 * referencing `platform_tenant` (which has no table because {@see \SolidWorx\Platform\PlatformBundle\Entity\Tenant}
 * is demoted to a mapped superclass), causing PostgreSQL fresh installs and schema validation to fail.
 */
#[AsDoctrineListener(event: Events::loadClassMetadata)]
final readonly class PlatformInvitationMappingListener
{
    public function __construct(
        #[Autowire(param: 'solidworx_platform.multi_tenancy.enabled')]
        private bool $multiTenancyEnabled = false,
    ) {
    }

    public function loadClassMetadata(LoadClassMetadataEventArgs $event): void
    {
        if ($this->multiTenancyEnabled) {
            return;
        }

        $metadata = $event->getClassMetadata();
        if ($metadata->getName() !== Invitation::class) {
            return;
        }

        $metadata->associationMappings = [];
        $metadata->isMappedSuperclass = true;
        $metadata->isEmbeddedClass = false;
        $metadata->setCustomRepositoryClass(repositoryClassName: null);
    }
}
