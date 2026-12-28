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

namespace SolidInvoice\MoneyBundle\Form\Type;

use Doctrine\Common\Collections\ArrayCollection;
use Generator;
use Money\Currencies\ISOCurrencies;
use Money\Currency;
use Override;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<mixed>
 */
class CurrencyType extends AbstractType
{
    public function __construct(
        private readonly string $locale,
        private readonly ?RequestStack $requestStack = null,
    ) {
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('cad_only', false);
        $resolver->setAllowedTypes('cad_only', 'bool');

        $resolver->setDefault('choices', function (Options $options): array {
            if ($options['cad_only'] === true) {
                $activeLocale = $this->requestStack?->getCurrentRequest()?->getLocale() ?? $this->locale;
                $name = Currencies::getName('CAD', $activeLocale);

                return [sprintf('%s (CAD)', $name) => 'CAD'];
            }

            return iterator_to_array($this->getCurrencyChoices());
        });
    }

    #[Override]
    public function getParent(): string
    {
        return ChoiceType::class;
    }

    /**
     * @return Generator<string, string>
     */
    private function getCurrencyChoices(): Generator
    {
        $activeLocale = $this->requestStack?->getCurrentRequest()?->getLocale() ?? $this->locale;
        $currencyList = Currencies::getNames($activeLocale);

        $collection = new ArrayCollection(iterator_to_array(new ISOCurrencies()->getIterator()))
            ->filter(fn (Currency $currency): bool => array_key_exists($currency->getCode(), $currencyList));

        foreach ($collection as $currency) {
            if (empty($currency->getCode())) {
                continue;
            }

            yield $currencyList[$currency->getCode()] => $currency->getCode();
        }
    }
}
