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

namespace SolidInvoice\CoreBundle\Locale;

use function in_array;
use function strtolower;
use function substr;

/**
 * Central registry for supported Canadian bilingual locales (French default, English secondary).
 */
final class SupportedLocales
{
    public const string DEFAULT_LOCALE = 'fr';

    /** @var list<string> */
    public const array SUPPORTED = ['fr', 'en'];

    public const string DEFAULT_TIMEZONE = 'America/Toronto';

    /** @var list<string> */
    public const array CANADIAN_TIMEZONES = [
        'America/Toronto',
        'America/Montreal',
        'America/Vancouver',
        'America/Edmonton',
        'America/Winnipeg',
        'America/Halifax',
        'America/St_Johns',
        'America/Regina',
        'America/Moncton',
        'America/Whitehorse',
        'America/Yellowknife',
        'America/Iqaluit',
    ];

    public static function isSupported(?string $locale): bool
    {
        if ($locale === null || $locale === '') {
            return false;
        }

        return in_array(self::extractLanguage($locale), self::SUPPORTED, true);
    }

    public static function normalize(?string $locale, string $fallback = self::DEFAULT_LOCALE): string
    {
        if ($locale !== null && $locale !== '') {
            $lang = self::extractLanguage($locale);
            if (in_array($lang, self::SUPPORTED, true)) {
                return $lang;
            }
        }

        $fallbackLang = self::extractLanguage($fallback);

        return in_array($fallbackLang, self::SUPPORTED, true) ? $fallbackLang : self::DEFAULT_LOCALE;
    }

    public static function toIcuLocale(?string $locale): string
    {
        return match (self::normalize($locale)) {
            'en' => 'en_CA',
            default => 'fr_CA',
        };
    }

    /**
     * @return array<string, string> Label => locale code
     */
    public static function choices(): array
    {
        return [
            'Français (Canada)' => 'fr',
            'English (Canada)' => 'en',
        ];
    }

    private static function extractLanguage(string $locale): string
    {
        return strtolower(substr(str_replace('-', '_', trim($locale)), 0, 2));
    }
}
