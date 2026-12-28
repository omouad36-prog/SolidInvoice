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

namespace SolidInvoice\CoreBundle\Form\Type;

use Money\Currency;
use SolidInvoice\CoreBundle\Entity\Product;
use SolidInvoice\SettingsBundle\SystemConfig;
use SolidInvoice\TaxBundle\Entity\Tax;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Throwable;

/**
 * @extends AbstractType<Product>
 */
final class ProductType extends AbstractType
{
    public function __construct(
        private readonly SystemConfig $systemConfig,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $currency = $this->resolveCurrency();

        $builder
            ->add('name', TextType::class, [
                'label' => 'product.form.name',
                'required' => true,
            ])
            ->add('description', TextareaType::class, [
                'label' => 'product.form.description',
                'required' => false,
                'attr' => ['rows' => 3],
            ])
            ->add('price', MoneyType::class, [
                'label' => 'product.form.price',
                'currency' => $currency,
                'required' => true,
            ])
            ->add('defaultTax', EntityType::class, [
                'class' => Tax::class,
                'label' => 'product.form.default_tax',
                'placeholder' => 'product.form.tax_placeholder',
                'required' => false,
            ])
            ->add('secondaryTax', EntityType::class, [
                'class' => Tax::class,
                'label' => 'product.form.secondary_tax',
                'help' => 'product.form.secondary_tax_help',
                'placeholder' => 'product.form.tax_placeholder',
                'required' => false,
            ])
            ->add('active', CheckboxType::class, [
                'label' => 'product.form.active',
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Product::class,
        ]);
    }

    private function resolveCurrency(): Currency
    {
        try {
            return $this->systemConfig->getCurrency();
        } catch (Throwable) {
            return new Currency('CAD');
        }
    }
}
