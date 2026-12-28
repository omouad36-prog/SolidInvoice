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

namespace SolidInvoice\TaxBundle\Canada;

use SolidInvoice\TaxBundle\Entity\Tax;
use SolidInvoice\TaxBundle\Enum\TaxCategory;

/**
 * Verified official Canadian federal and provincial/territorial sales tax presets.
 *
 * All provincial taxes (including Québec QST at 9.975% since January 1, 2013) are
 * calculated independently on the pre-tax subtotal (compound = false).
 * Nova Scotia HST reflects the official CRA reduction from 15% to 14% effective April 1, 2025.
 *
 * Presets are strictly opt-in so unregistered small suppliers are never charged taxes automatically.
 */
final class CanadianTaxPresets
{
    /**
     * @return array<string, array{
     *     code: string,
     *     label_key: string,
     *     summary: string,
     *     rates: list<array{name_fr: string, name_en: string, rate: float, type: string, category: TaxCategory, compound: bool}>
     * }>
     */
    public static function all(): array
    {
        $gst = [
            'name_fr' => 'TPS',
            'name_en' => 'GST',
            'rate' => 5.0,
            'type' => Tax::TYPE_EXCLUSIVE,
            'category' => TaxCategory::Standard,
            'compound' => false,
        ];

        return [
            'QC' => [
                'code' => 'QC',
                'label_key' => 'tax.presets.canada.qc',
                'summary' => 'TPS/GST 5% + TVQ/QST 9.975%',
                'rates' => [
                    $gst,
                    [
                        'name_fr' => 'TVQ',
                        'name_en' => 'QST',
                        'rate' => 9.975,
                        'type' => Tax::TYPE_EXCLUSIVE,
                        'category' => TaxCategory::Standard,
                        'compound' => false,
                    ],
                ],
            ],
            'ON' => [
                'code' => 'ON',
                'label_key' => 'tax.presets.canada.on',
                'summary' => 'TVH/HST 13%',
                'rates' => [
                    [
                        'name_fr' => 'TVH (ON)',
                        'name_en' => 'HST (ON)',
                        'rate' => 13.0,
                        'type' => Tax::TYPE_EXCLUSIVE,
                        'category' => TaxCategory::Standard,
                        'compound' => false,
                    ],
                ],
            ],
            'BC' => [
                'code' => 'BC',
                'label_key' => 'tax.presets.canada.bc',
                'summary' => 'TPS/GST 5% + TVP/PST 7%',
                'rates' => [
                    $gst,
                    [
                        'name_fr' => 'TVP (BC)',
                        'name_en' => 'PST (BC)',
                        'rate' => 7.0,
                        'type' => Tax::TYPE_EXCLUSIVE,
                        'category' => TaxCategory::Standard,
                        'compound' => false,
                    ],
                ],
            ],
            'MB' => [
                'code' => 'MB',
                'label_key' => 'tax.presets.canada.mb',
                'summary' => 'TPS/GST 5% + TVD/RST 7%',
                'rates' => [
                    $gst,
                    [
                        'name_fr' => 'TVD (MB)',
                        'name_en' => 'RST (MB)',
                        'rate' => 7.0,
                        'type' => Tax::TYPE_EXCLUSIVE,
                        'category' => TaxCategory::Standard,
                        'compound' => false,
                    ],
                ],
            ],
            'SK' => [
                'code' => 'SK',
                'label_key' => 'tax.presets.canada.sk',
                'summary' => 'TPS/GST 5% + TVP/PST 6%',
                'rates' => [
                    $gst,
                    [
                        'name_fr' => 'TVP (SK)',
                        'name_en' => 'PST (SK)',
                        'rate' => 6.0,
                        'type' => Tax::TYPE_EXCLUSIVE,
                        'category' => TaxCategory::Standard,
                        'compound' => false,
                    ],
                ],
            ],
            'NS' => [
                'code' => 'NS',
                'label_key' => 'tax.presets.canada.ns',
                'summary' => 'TVH/HST 14%',
                'rates' => [
                    [
                        'name_fr' => 'TVH (NS)',
                        'name_en' => 'HST (NS)',
                        'rate' => 14.0,
                        'type' => Tax::TYPE_EXCLUSIVE,
                        'category' => TaxCategory::Standard,
                        'compound' => false,
                    ],
                ],
            ],
            'NB' => [
                'code' => 'NB',
                'label_key' => 'tax.presets.canada.nb',
                'summary' => 'TVH/HST 15%',
                'rates' => [
                    [
                        'name_fr' => 'TVH (NB)',
                        'name_en' => 'HST (NB)',
                        'rate' => 15.0,
                        'type' => Tax::TYPE_EXCLUSIVE,
                        'category' => TaxCategory::Standard,
                        'compound' => false,
                    ],
                ],
            ],
            'NL' => [
                'code' => 'NL',
                'label_key' => 'tax.presets.canada.nl',
                'summary' => 'TVH/HST 15%',
                'rates' => [
                    [
                        'name_fr' => 'TVH (NL)',
                        'name_en' => 'HST (NL)',
                        'rate' => 15.0,
                        'type' => Tax::TYPE_EXCLUSIVE,
                        'category' => TaxCategory::Standard,
                        'compound' => false,
                    ],
                ],
            ],
            'PE' => [
                'code' => 'PE',
                'label_key' => 'tax.presets.canada.pe',
                'summary' => 'TVH/HST 15%',
                'rates' => [
                    [
                        'name_fr' => 'TVH (PE)',
                        'name_en' => 'HST (PE)',
                        'rate' => 15.0,
                        'type' => Tax::TYPE_EXCLUSIVE,
                        'category' => TaxCategory::Standard,
                        'compound' => false,
                    ],
                ],
            ],
            'FED_GST' => [
                'code' => 'FED_GST',
                'label_key' => 'tax.presets.canada.fed_gst',
                'summary' => 'TPS/GST 5% (AB, NT, NU, YT)',
                'rates' => [
                    $gst,
                ],
            ],
            'EXEMPT' => [
                'code' => 'EXEMPT',
                'label_key' => 'tax.presets.canada.exempt',
                'summary' => '0% (Exempt / Exonéré & Zero-Rated / Détaxé)',
                'rates' => [
                    [
                        'name_fr' => 'Exonéré',
                        'name_en' => 'Tax Exempt',
                        'rate' => 0.0,
                        'type' => Tax::TYPE_EXCLUSIVE,
                        'category' => TaxCategory::Exempt,
                        'compound' => false,
                    ],
                    [
                        'name_fr' => 'Détaxé (0%)',
                        'name_en' => 'Zero-Rated (0%)',
                        'rate' => 0.0,
                        'type' => Tax::TYPE_EXCLUSIVE,
                        'category' => TaxCategory::ZeroRated,
                        'compound' => false,
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array{
     *     code: string,
     *     label_key: string,
     *     summary: string,
     *     rates: list<array{name_fr: string, name_en: string, rate: float, type: string, category: TaxCategory, compound: bool}>
     * }|null
     */
    public static function get(string $code): ?array
    {
        return self::all()[strtoupper($code)] ?? null;
    }
}
