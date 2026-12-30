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

namespace SolidInvoice\TaxBundle\Calculator;

use Brick\Math\BigDecimal;
use SolidInvoice\CoreBundle\Entity\Discount;

/** Compute a sale-time discount in minor units, before taxes. */
final class SaleDiscount
{
    public static function amount(Discount $discount, BigDecimal $subtotal, Rounder $rounder): BigDecimal
    {
        if (! $subtotal->isPositive()) {
            return BigDecimal::zero();
        }

        $percentage = BigDecimal::of((string) ($discount->getValuePercentage() ?? 0));
        if ($discount->isPercentageInBasisPoints()) {
            $percentage = $percentage->dividedBy(100, 10, $rounder->getStrategy()->toRoundingMode());
        }

        $amount = match ($discount->getType()) {
            Discount::TYPE_PERCENTAGE => $subtotal
                ->multipliedBy($percentage)
                ->dividedBy(100, 0, $rounder->getStrategy()->toRoundingMode()),
            Discount::TYPE_MONEY => $rounder->round($discount->getValueMoney()),
            default => BigDecimal::zero(),
        };

        if (! $amount->isPositive()) {
            return BigDecimal::zero();
        }

        return $amount->isGreaterThan($subtotal) ? $subtotal : $amount;
    }
}
