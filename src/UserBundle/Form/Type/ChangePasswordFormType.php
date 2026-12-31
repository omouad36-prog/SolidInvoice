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

namespace SolidInvoice\UserBundle\Form\Type;

use SolidInvoice\UserBundle\Security\NewPasswordPolicy;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\Callback;

/**
 * @extends AbstractType<mixed>
 */
final class ChangePasswordFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('plainPassword', RepeatedType::class, [
                'type' => PasswordType::class,
                'options' => [
                    'attr' => [
                        'autocomplete' => 'new-password',
                        'minlength' => NewPasswordPolicy::MIN_LENGTH,
                        'maxlength' => NewPasswordPolicy::MAX_BYTES,
                    ],
                ],
                'first_options' => [
                    'constraints' => [
                        new Callback(callback: [NewPasswordPolicy::class, 'validate']),
                    ],
                    'label' => 'change_password.form.new_password',
                ],
                'second_options' => [
                    'label' => 'change_password.form.repeat_password',
                ],
                'invalid_message' => 'user.password.fields_match',
                // Instead of being set onto the object directly,
                // this is read and encoded in the controller
                'mapped' => false,
            ])
        ;
    }
}
