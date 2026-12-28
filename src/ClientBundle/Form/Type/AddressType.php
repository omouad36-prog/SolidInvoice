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

namespace SolidInvoice\ClientBundle\Form\Type;

use Override;
use SolidInvoice\ClientBundle\Entity\Address;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CountryType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @see \SolidInvoice\ClientBundle\Tests\Form\Type\AddressTypeTest
 * @extends AbstractType<array{type?: mixed, street1: mixed, street2: mixed, city: mixed, state: mixed, zip: mixed, country: mixed}>
 */
class AddressType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if ($options['show_type'] === true) {
            $builder->add('type', ChoiceType::class, [
                'label' => 'client.address.type.label',
                'choices' => [
                    'client.address.type.billing' => Address::TYPE_BILLING,
                    'client.address.type.shipping' => Address::TYPE_SHIPPING,
                ],
                'required' => false,
                'empty_data' => Address::TYPE_BILLING,
            ]);
        }

        $builder->add('street1', null, ['label' => 'client.address.street1']);
        $builder->add('street2', null, ['label' => 'client.address.street2']);
        $builder->add('city', null, ['label' => 'client.address.city']);
        $builder->add('state', null, [
            'label' => 'client.address.state',
            'attr' => ['placeholder' => 'QC / ON / BC'],
        ]);
        $builder->add('zip', null, [
            'label' => 'client.address.zip',
            'attr' => ['placeholder' => 'H2Y 1C6'],
        ]);
        $builder->add(
            'country',
            CountryType::class,
            [
                'label' => 'client.address.country.label',
                'placeholder' => 'client.address.country.select',
                'preferred_choices' => ['CA'],
                'required' => false,
            ]
        );
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'show_type' => true,
        ]);
        $resolver->setAllowedTypes('show_type', 'bool');
    }

    #[Override]
    public function getBlockPrefix(): string
    {
        return 'address';
    }
}
