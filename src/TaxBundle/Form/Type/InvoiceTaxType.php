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

namespace SolidInvoice\TaxBundle\Form\Type;

use Override;
use SolidInvoice\TaxBundle\Entity\InvoiceTax;
use SolidInvoice\TaxBundle\Entity\Tax;
use SolidInvoice\TaxBundle\Enum\TaxCategory;
use SolidInvoice\TaxBundle\Enum\TaxDirection;
use SolidInvoice\TaxBundle\Repository\TaxRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * @extends AbstractType<InvoiceTax>
 */
final class InvoiceTaxType extends AbstractType
{
    public function __construct(
        private readonly ?TaxRepository $taxRepository = null,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $taxOptions = [
            'class' => Tax::class,
            'placeholder' => 'tax.invoice_tax.tax.placeholder',
            'required' => true,
            'choice_label' => static function (Tax $tax): string | TranslatableMessage {
                $rate = $tax->getRate() ?? 0;
                $category = $tax->getCategory();
                $rateLabel = $tax->getType() === Tax::TYPE_FLAT_RATE ? (string) $rate : $rate . '%';
                $base = sprintf('%s (%s)', $tax->getName() ?? '', $rateLabel);

                $categoryKey = match ($category) {
                    TaxCategory::Exempt => 'tax.choice.exempt',
                    TaxCategory::OutOfScope => 'tax.choice.out_of_scope',
                    TaxCategory::ZeroRated => 'tax.choice.zero_rated',
                    TaxCategory::ReverseCharge => 'tax.choice.reverse_charge',
                    TaxCategory::Standard => null,
                };

                return $categoryKey === null ? $base : new TranslatableMessage('tax.choice.category_label', [
                    '%label%' => $base,
                    '%category%' => new TranslatableMessage($categoryKey),
                ]);
            },
            'attr' => [
                'class' => 'invoice-tax-select',
                'data-invoice-tax-target' => 'tax',
            ],
        ];

        if ($this->taxRepository instanceof TaxRepository) {
            $taxOptions['choices'] = $this->taxRepository->findAll();
        }

        $builder
            ->add('tax', EntityType::class, $taxOptions)
            ->add('direction', EnumType::class, [
                'class' => TaxDirection::class,
                'required' => true,
                'placeholder' => false,
                'empty_data' => TaxDirection::Additive->value,
                'choice_label' => static fn (TaxDirection $direction): string => $direction->translationKey(),
                'attr' => [
                    'data-invoice-tax-target' => 'direction',
                ],
            ])
            ->add('note', TextType::class, [
                'required' => false,
                'label' => 'tax.invoice_tax.note.label',
                'attr' => [
                    'data-invoice-tax-target' => 'note',
                    'placeholder' => 'tax.invoice_tax.note.placeholder',
                ],
            ])
            ->add('sequence', HiddenType::class, [
                'required' => false,
                'empty_data' => '0',
                'attr' => [
                    'data-invoice-tax-target' => 'sequence',
                ],
            ]);

        // Populate/refresh snapshot fields (name/rate/category/type) from the selected Tax
        // entity whenever the InvoiceTax is not yet frozen (snapshottedAt === null).
        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event): void {
            $invoiceTax = $event->getData();
            if (! $invoiceTax instanceof InvoiceTax) {
                return;
            }

            if ($invoiceTax->getSnapshottedAt() !== null) {
                return;
            }

            $tax = $invoiceTax->getTax();
            if (! $tax instanceof Tax) {
                return;
            }

            $invoiceTax->snapshotFrom($tax);
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => InvoiceTax::class,
        ]);
    }

    #[Override]
    public function getBlockPrefix(): string
    {
        return 'invoice_tax';
    }
}
