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

namespace SolidInvoice\MoneyBundle\Form\Extension;

use Locale;
use Money\Currency;
use NumberFormatter;
use SolidInvoice\MoneyBundle\Currency\CurrencyScale;
use SolidInvoice\MoneyBundle\Form\DataTransformer\ViewTransformer;
use SolidInvoice\SettingsBundle\SystemConfig;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use function count;
use function explode;
use function is_string;
use function preg_match;
use function preg_replace;
use function str_contains;
use function str_replace;
use function strrpos;
use function trim;

final class MoneyExtension extends AbstractTypeExtension
{
    public function __construct(
        private readonly SystemConfig $config,
        private readonly CurrencyScale $currencyScale,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addViewTransformer(new ViewTransformer($options['currency'], $this->currencyScale), true);

        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
            $data = $event->getData();
            if (! is_string($data)) {
                return;
            }

            $normalized = self::normalizeSubmittedAmount($data);
            if ($normalized !== $data) {
                $event->setData($normalized);
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('currency', fn (Options $options): Currency => $this->config->getCurrency());
        $resolver->setAllowedTypes('currency', [Currency::class]);
    }

    public static function getExtendedTypes(): iterable
    {
        yield MoneyType::class;
    }

    /**
     * Normalizes submitted localized currency strings (e.g. "100,00 CAD", "$100.00", "1 234,56",
     * "1,234.56", "100.5", "100,5") to the active locale's decimal separator without grouping
     * characters or currency labels so Symfony's MoneyToLocalizedStringTransformer always parses
     * French commas and English points reliably in either locale.
     */
    public static function normalizeSubmittedAmount(string $raw): string
    {
        $cleaned = trim(str_replace(["\xc2\xa0", "\xe2\x80\xaf", ' '], '', $raw));
        if ($cleaned === '') {
            return '';
        }

        // Strip leading/trailing currency symbols or ISO codes (e.g. $, CA$, C$, CAD, USD, €, £)
        $cleaned = (string) preg_replace('/^(?:CA\$|C\$|[$€£¥]|CAD|USD|EUR|GBP)+/i', '', $cleaned);
        $cleaned = (string) preg_replace('/(?:CA\$|C\$|[$€£¥]|CAD|USD|EUR|GBP)+$/i', '', $cleaned);
        $cleaned = trim($cleaned);

        if ($cleaned === '') {
            return '';
        }

        // Only normalize strings that look like numeric inputs (optional sign, digits, separators).
        // Let clearly invalid text (e.g. "abc") fall through so Form validation rejects it.
        if (! preg_match('/^[+-]?[\d.,]+$/', $cleaned)) {
            return $raw;
        }

        $hasComma = str_contains($cleaned, ',');
        $hasDot = str_contains($cleaned, '.');

        if ($hasComma && $hasDot) {
            $lastComma = strrpos($cleaned, ',');
            $lastDot = strrpos($cleaned, '.');
            if ($lastComma > $lastDot) {
                $canonical = str_replace('.', '', $cleaned);
                $canonical = str_replace(',', '.', $canonical);
            } else {
                $canonical = str_replace(',', '', $cleaned);
            }
        } elseif ($hasComma) {
            $parts = explode(',', $cleaned);
            if (count($parts) === 2) {
                $canonical = $parts[0] . '.' . $parts[1];
            } else {
                $canonical = str_replace(',', '', $cleaned);
            }
        } elseif ($hasDot) {
            $parts = explode('.', $cleaned);
            if (count($parts) === 2) {
                $canonical = $cleaned;
            } else {
                $canonical = str_replace('.', '', $cleaned);
            }
        } else {
            $canonical = $cleaned;
        }

        $decimalSeparator = (new NumberFormatter(Locale::getDefault(), NumberFormatter::DECIMAL))
            ->getSymbol(NumberFormatter::DECIMAL_SEPARATOR_SYMBOL);

        if (! is_string($decimalSeparator) || $decimalSeparator === '') {
            $decimalSeparator = '.';
        }

        return str_replace('.', $decimalSeparator, $canonical);
    }
}
