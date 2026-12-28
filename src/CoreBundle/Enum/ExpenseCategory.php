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

namespace SolidInvoice\CoreBundle\Enum;

enum ExpenseCategory: string
{
    case Office = 'office';
    case Software = 'software';
    case Travel = 'travel';
    case Meals = 'meals';
    case Utilities = 'utilities';
    case Marketing = 'marketing';
    case Equipment = 'equipment';
    case ProfessionalFees = 'professional_fees';
    case Supplies = 'supplies';
    case Rent = 'rent';
    case Other = 'other';

    public function labelKey(): string
    {
        return 'expense.category.' . $this->value;
    }

    /**
     * @return array<string, string>
     */
    public static function choices(): array
    {
        $choices = [];
        foreach (self::cases() as $case) {
            $choices[$case->labelKey()] = $case->value;
        }

        return $choices;
    }
}
