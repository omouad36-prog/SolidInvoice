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
use SolidInvoice\TaxBundle\Entity\LineTax;
use SolidInvoice\TaxBundle\Entity\Tax;
use SolidInvoice\TaxBundle\Enum\TaxCategory;
use SolidInvoice\TaxBundle\Repository\TaxRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * @extends AbstractType<LineTax>
 */
final class LineTaxType extends AbstractType
{
    public function __construct(
        private readonly ?TaxRepository $taxRepository = null,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $taxOptions = [
            'class' => Tax::class,
            'placeholder' => 'tax.line_tax.tax.placeholder',
            'required' => false,
            'choice_label' => static function (Tax $tax): string | TranslatableMessage {
                $rate = $tax->getRate() ?? 0;
                $category = $tax->getCategory();
                $rateLabel = $tax->getType() === Tax::TYPE_FLAT_RATE ? (string) $rate : $rate . '%';
                $base = sprintf('%s (%s)', $tax->getName() ?? '', $rateLabel);

                if ($tax->isCompound()) {
                    $base = new TranslatableMessage('tax.choice.compound_label', [
                        '%name%' => $tax->getName() ?? '',
                        '%rate%' => $rateLabel,
                    ]);
                }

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
                'class' => 'line-tax-select',
                'data-line-tax-target' => 'tax',
            ],
        ];

        if ($this->taxRepository instanceof TaxRepository) {
            $taxOptions['choices'] = $this->taxRepository->findAll();
        }

        $builder
            ->add('tax', EntityType::class, $taxOptions)
            ->add('sequence', HiddenType::class, [
                'required' => false,
                'empty_data' => '0',
                'attr' => [
                    'data-line-tax-target' => 'sequence',
                ],
            ]);

        // Populate/refresh snapshot fields (name/rate/category/type/compound) from the
        // selected Tax entity whenever the LineTax is not yet frozen (snapshottedAt === null).
        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event): void {
            $lineTax = $event->getData();
            if (! $lineTax instanceof LineTax) {
                return;
            }

            if ($lineTax->getSnapshottedAt() !== null) {
                return;
            }

            $tax = $lineTax->getTax();
            if (! $tax instanceof Tax) {
                return;
            }

            $lineTax->snapshotFrom($tax);
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => LineTax::class,
        ]);
    }

    #[Override]
    public function getBlockPrefix(): string
    {
        return 'line_tax';
    }
}
