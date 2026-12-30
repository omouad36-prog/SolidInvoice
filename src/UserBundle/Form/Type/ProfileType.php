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

use SolidInvoice\CoreBundle\Locale\SupportedLocales;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Security\Core\Validator\Constraints\UserPassword;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * @see \SolidInvoice\UserBundle\Tests\Form\Type\ProfileTypeTest
 * @extends AbstractType<User>
 */
class ProfileType extends AbstractType
{
    public function __construct(#[Autowire('%env(bool:SOLIDINVOICE_PUBLIC_SIGNUP_V1)%')] private readonly bool $publicSignupV1 = false)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('firstName')
            ->add('lastName')
            ->add('email', EmailType::class, ['disabled' => $this->publicSignupV1])
            ->add('mobile')
            ->add('preferred_locale', ChoiceType::class, [
                'label' => 'profile.form.preferred_locale',
                'mapped' => false,
                'choices' => SupportedLocales::choices(),
                'data' => SupportedLocales::normalize($options['preferred_locale']),
            ])
            ->add('current_password', PasswordType::class, [
                'label' => 'change_password.form.current_password',
                'mapped' => false,
                'constraints' => [
                    new NotBlank(),
                    new UserPassword(),
                ],
                'attr' => [
                    'autocomplete' => 'current-password',
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => User::class,
            'csrf_token_id' => 'profile',
            'preferred_locale' => SupportedLocales::DEFAULT_LOCALE,
        ]);
        $resolver->setAllowedTypes('preferred_locale', ['string', 'null']);
    }
}
