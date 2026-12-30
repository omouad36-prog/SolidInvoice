<?php

declare(strict_types=1);

/*
 * This file is part of SolidInvoice project.
 * This source file is subject to the MIT license in LICENSE.
 */

namespace SolidInvoice\CoreBundle\Traits\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * NULL provenance is reserved for existing, pre-migration documents.
 * A nullable claim avoids rewriting or invalidating legacy duplicate identifiers.
 * Every newly numbered document and changed identifier receives a unique claim.
 */
trait HasBillingNumberIntegrity
{
    #[ORM\Column(name: 'billing_number_automatic', type: Types::BOOLEAN, nullable: true)]
    private ?bool $automaticBillingNumber = null;

    #[ORM\Column(name: 'billing_number_claim', type: Types::STRING, length: 255, nullable: true)]
    private ?string $billingNumberClaim = null;

    public function getAutomaticBillingNumber(): ?bool
    {
        return $this->automaticBillingNumber;
    }

    public function setAutomaticBillingNumber(bool $automatic): void
    {
        $this->automaticBillingNumber = $automatic;
    }

    public function getBillingNumberClaim(): ?string
    {
        return $this->billingNumberClaim;
    }

    public function setBillingNumberClaim(?string $claim): void
    {
        $this->billingNumberClaim = $claim;
    }
}
