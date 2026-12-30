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

namespace SolidInvoice\PaymentBundle\Form\Methods;

use Override;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Configuration form for Interac e-Transfer (manual verification required).
 *
 * @extends AbstractType<array<string, mixed>>
 */
class InteracETransfer extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('recipient_email', EmailType::class, [
            'label' => 'payment.offline.field.recipient_email.label',
            'help' => 'payment.offline.field.recipient_email.help',
            'required' => false,
            'constraints' => [new Assert\NotBlank(), new Assert\Email()],
            'attr' => ['placeholder' => 'paiements@entreprise.ca'],
        ]);

        $builder->add('payment_terms', TextType::class, [
            'label' => 'payment.offline.field.payment_terms.label',
            'help' => 'payment.offline.field.payment_terms.help',
            'required' => false,
            'attr' => ['placeholder' => 'payment.offline.field.payment_terms.placeholder'],
        ]);

        $builder->add('instructions_fr', TextareaType::class, [
            'label' => 'payment.offline.field.instructions_fr.label',
            'help' => 'payment.offline.field.instructions_fr.help',
            'required' => false,
            'attr' => ['rows' => 3],
        ]);

        $builder->add('instructions_en', TextareaType::class, [
            'label' => 'payment.offline.field.instructions_en.label',
            'help' => 'payment.offline.field.instructions_en.help',
            'required' => false,
            'attr' => ['rows' => 3],
        ]);

        $builder->add('show_on_invoice', ChoiceType::class, [
            'label' => 'payment.offline.field.show_on_invoice.label',
            'choices' => [
                'yes' => '1',
                'no' => '0',
            ],
            'empty_data' => '1',
            'required' => false,
        ]);
    }

    #[Override]
    public function getBlockPrefix(): string
    {
        return 'interac_etransfer';
    }
}
