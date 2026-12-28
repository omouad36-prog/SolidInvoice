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
use SolidInvoice\CoreBundle\Entity\Expense;
use SolidInvoice\CoreBundle\Enum\ExpenseCategory;
use SolidInvoice\SettingsBundle\SystemConfig;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Throwable;

/**
 * @extends AbstractType<Expense>
 */
final class ExpenseType extends AbstractType
{
    public function __construct(
        private readonly SystemConfig $systemConfig,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $currency = $this->resolveCurrency();

        $builder
            ->add('description', TextType::class, [
                'label' => 'expense.form.description',
                'required' => true,
            ])
            ->add('vendor', TextType::class, [
                'label' => 'expense.form.vendor',
                'required' => false,
                'attr' => ['placeholder' => 'expense.form.vendor_placeholder'],
            ])
            ->add('category', ChoiceType::class, [
                'label' => 'expense.form.category',
                'choices' => ExpenseCategory::choices(),
                'required' => true,
            ])
            ->add('expenseDate', DateType::class, [
                'label' => 'expense.form.date',
                'input' => 'datetime_immutable',
                'widget' => 'single_text',
                'required' => true,
            ])
            ->add('amount', MoneyType::class, [
                'label' => 'expense.form.amount',
                'currency' => $currency,
                'required' => true,
            ])
            ->add('taxAmount', MoneyType::class, [
                'label' => 'expense.form.tax_amount',
                'help' => 'expense.form.tax_amount_help',
                'currency' => $currency,
                'required' => false,
            ])
            ->add('paymentMethod', ChoiceType::class, [
                'label' => 'expense.form.payment_method',
                'choices' => [
                    'expense.payment_method.interac' => 'interac',
                    'expense.payment_method.bank_transfer' => 'bank_transfer',
                    'expense.payment_method.cash' => 'cash',
                    'expense.payment_method.card' => 'card',
                    'expense.payment_method.cheque' => 'cheque',
                    'expense.payment_method.other' => 'other',
                ],
                'required' => true,
            ])
            ->add('reference', TextType::class, [
                'label' => 'expense.form.reference',
                'required' => false,
                'attr' => ['placeholder' => 'expense.form.reference_placeholder'],
            ])
            ->add('notes', TextareaType::class, [
                'label' => 'expense.form.notes',
                'required' => false,
                'attr' => ['rows' => 3],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Expense::class,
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
