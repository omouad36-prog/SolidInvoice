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
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Component\Validator\Constraints\Image;
use Throwable;

/**
 * @extends AbstractType<Product>
 */
final class ProductType extends AbstractType
{
    public function __construct(
        private readonly SystemConfig $systemConfig,
        private readonly TranslatorInterface $translator,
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
            ->add('sku', TextType::class, [
                'label' => 'product.form.sku',
                'required' => false,
                'attr' => ['placeholder' => 'product.form.sku_placeholder'],
            ])
            ->add('category', TextType::class, [
                'label' => 'product.form.category',
                'required' => false,
                'attr' => ['placeholder' => 'product.form.category_placeholder'],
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
            ->add('purchaseCost', MoneyType::class, [
                'label' => 'product.form.purchase_cost',
                'help' => 'product.form.purchase_cost_help',
                'currency' => $currency,
                'required' => false,
            ])
            ->add('size', TextType::class, [
                'label' => 'product.form.size',
                'required' => false,
                'attr' => ['placeholder' => 'product.form.size_placeholder'],
            ])
            ->add('colour', TextType::class, [
                'label' => 'product.form.colour',
                'required' => false,
                'attr' => ['placeholder' => 'product.form.colour_placeholder'],
            ])
            ->add('imageFile', FileType::class, [
                'label' => 'product.form.image',
                'help' => 'product.form.image_help',
                'mapped' => false,
                'required' => false,
                'constraints' => [
                    new Image(
                        maxSize: '2M',
                        mimeTypes: ['image/jpeg', 'image/png', 'image/webp'],
                    ),
                ],
            ])
            ->add('trackInventory', CheckboxType::class, [
                'label' => 'product.form.track_inventory',
                'help' => 'product.form.track_inventory_help',
                'required' => false,
            ])
            ->add('stockQuantity', IntegerType::class, [
                'label' => 'product.form.stock_quantity',
                'required' => false,
                'attr' => ['min' => 0],
            ])
            ->add('defaultTax', EntityType::class, [
                'class' => Tax::class,
                'choice_label' => $this->taxChoiceLabel(...),
                'choice_translation_domain' => false,
                'label' => 'product.form.default_tax',
                'placeholder' => 'product.form.tax_placeholder',
                'required' => false,
            ])
            ->add('secondaryTax', EntityType::class, [
                'class' => Tax::class,
                'choice_label' => $this->taxChoiceLabel(...),
                'choice_translation_domain' => false,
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

    private function taxChoiceLabel(Tax $tax): string
    {
        $rate = $tax->getRate() ?? 0;

        return $this->translator->trans('tax.choice.product', [
            '%rate%' => $tax->getType() === Tax::TYPE_FLAT_RATE ? (string) $rate : $rate . '%',
            '%name%' => $tax->getName() ?? '',
            '%type%' => $this->translator->trans((string) $tax->getType()),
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
