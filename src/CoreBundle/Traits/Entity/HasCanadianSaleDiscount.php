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

namespace SolidInvoice\CoreBundle\Traits\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use SolidInvoice\ClientBundle\Entity\Client;

/**
 * Version the calculation policy so old issued documents retain their original tax
 * and discount semantics. New documents opt in; migration leaves old rows false.
 */
trait HasCanadianSaleDiscount
{
    #[ORM\Column(name: 'canadian_sale_discount', type: Types::BOOLEAN, options: ['default' => false])]
    protected bool $canadianSaleDiscount = true;

    abstract public function getCurrencyCode(): ?string;

    abstract public function getClient(): ?Client;

    public function hasCanadianSaleDiscountPolicy(): bool
    {
        return $this->canadianSaleDiscount;
    }

    public function setCanadianSaleDiscountPolicy(bool $enabled): void
    {
        $this->canadianSaleDiscount = $enabled;
    }

    public function usesCanadianSaleDiscount(): bool
    {
        return $this->canadianSaleDiscount
            && ($this->getCurrencyCode() ?? $this->getClient()?->resolveKnownCurrencyCode()) === 'CAD';
    }
}
