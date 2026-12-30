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
use RuntimeException;
use SolidInvoice\ClientBundle\Entity\Address;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\CoreBundle\Enum\CustomFieldTarget;
use SolidInvoice\CoreBundle\Form\Type\CustomFieldValueCollectionType;
use SolidInvoice\InvoiceBundle\Enum\PaymentTerms;
use SolidInvoice\MoneyBundle\Form\Type\CurrencyType;
use SolidInvoice\SaasBundle\Feature\Feature;
use SolidInvoice\SettingsBundle\SystemConfig;
use SolidInvoice\TaxBundle\Form\Type\TaxIdentifierType;
use SolidWorx\Platform\PlatformBundle\Feature\FeatureGate;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\UX\LiveComponent\Form\Type\LiveCollectionType;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @see \SolidInvoice\ClientBundle\Tests\Form\Type\ClientTypeTest
 * @extends AbstractType<Client>
 */
class ClientType extends AbstractType
{
    public function __construct(
        private readonly FeatureGate $featureGate,
        private readonly SystemConfig $systemConfig,
        private readonly ?TranslatorInterface $translator = null,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('name', null, ['label' => 'client.form.name.label', 'sanitize_html' => true, 'allow_single_quotes' => true]);
        $builder->add('phone', TelType::class, [
            'label' => 'client.form.phone.label',
            'required' => false,
            'attr' => ['placeholder' => '(514) 555-0199'],
        ]);
        $builder->add('website', UrlType::class, ['label' => 'client.form.website.label', 'required' => false, 'default_protocol' => 'http']);
        $builder->add('notes', TextareaType::class, [
            'label' => 'client.form.notes.label',
            'help' => 'client.form.notes.help',
            'required' => false,
            'attr' => ['rows' => 3],
        ]);

        $defaultCurrency = $this->resolveDefaultCurrencyCode();
        $existingClient = $options['existing_client'];
        $client = $options['data'] ?? null;
        $legacyCurrency = $existingClient && $client instanceof Client
            && $client->getCurrencyCode() !== null && $client->getCurrencyCode() !== 'CAD';

        if ($defaultCurrency === 'CAD') {
            // Canadian V1 permits CAD on new client workflows. Never overwrite
            // historical non-CAD currencies when editing an existing client.
            $currencyOptions = [
                'label' => 'client.form.currency_code.label',
                'cad_only' => ! $legacyCurrency,
                'disabled' => $legacyCurrency,
                'required' => ! $existingClient,
                'placeholder' => $existingClient ? 'client.form.currency.empty_value' : false,
            ];
            if (! $existingClient) {
                $currencyOptions['data'] = 'CAD';
                $currencyOptions['empty_data'] = 'CAD';
            }
            if ($legacyCurrency) {
                $currencyOptions['help'] = 'client.form.currency.legacy_help';
            }
            $builder->add('currencyCode', CurrencyType::class, $currencyOptions);
            if (! $legacyCurrency) {
                $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
                    $form = $event->getForm();
                    if (! $form->get('currencyCode')->isSynchronized()) {
                        $form->addError(new FormError($this->translator?->trans('client.form.currency.cad_only') ?? 'New Canadian clients must use CAD.'));
                    }
                });
            }
        } elseif ($this->featureGate->isEnabled(Feature::MultiCurrency->value)) {
            $builder->add(
                'currencyCode',
                CurrencyType::class,
                [
                    'label' => 'client.form.currency_code.label',
                    'placeholder' => 'client.form.currency.empty_value',
                    'required' => false,
                ]
            );
        } else {
            $currencyOptions = [
                'label' => 'client.form.currency_code.label',
                'placeholder' => 'client.form.currency.empty_value',
                'required' => false,
                'disabled' => true,
                'feature_gated' => Feature::MultiCurrency->value,
            ];

            // A disabled feature applies the company currency to new clients only.
            // Existing records retain their original currency even when the plan changes.
            if (! $existingClient && $defaultCurrency !== null) {
                $currencyOptions['data'] = $defaultCurrency;
            }
            $builder->add('currencyCode', CurrencyType::class, $currencyOptions);

            if (! $existingClient) {
                $builder->addEventListener(FormEvents::SUBMIT, static function (FormEvent $event) use ($defaultCurrency): void {
                    $client = $event->getData();
                    if ($client instanceof Client && $defaultCurrency !== null) {
                        $client->setCurrencyCode($defaultCurrency);
                    }
                });
            }
        }

        $builder->add('paymentTerms', EnumType::class, [
            'class' => PaymentTerms::class,
            'choice_label' => static fn (PaymentTerms $terms): string => $terms->getLabel(),
            'label' => 'client.form.payment_terms.label',
            'help' => 'client.form.payment_terms.help',
            'required' => false,
            'placeholder' => new TranslatableMessage('client.form.payment_terms.placeholder', [
                '%terms%' => new TranslatableMessage(PaymentTerms::forClient(null, $this->systemConfig)->getLabel()),
            ]),
        ]);

        $builder->add(
            'contacts',
            LiveCollectionType::class,
            [
                'entry_type' => ContactType::class,
                'allow_add' => true,
                'allow_delete' => true,
                'button_delete_options' => [
                    'label_html' => true,
                ],
            ]
        );

        $builder->add(
            'addresses',
            LiveCollectionType::class,
            [
                'entry_type' => AddressType::class,
                'entry_options' => [
                    'data_class' => Address::class,
                ],
                'allow_add' => true,
                'allow_delete' => true,
                'required' => false,
            ]
        );

        $builder->add(
            'taxIdentifiers',
            LiveCollectionType::class,
            [
                'entry_type' => TaxIdentifierType::class,
                'allow_add' => true,
                'allow_delete' => true,
                'by_reference' => false,
                'required' => false,
            ]
        );

        if ($this->featureGate->isEnabled(Feature::CustomFields->value)) {
            $builder->add('customFields', CustomFieldValueCollectionType::class, [
                'target' => CustomFieldTarget::CLIENT,
                'parent_record' => $options['data'] ?? null,
                'manage_persistence' => false,
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Client::class,
            'validation_groups' => ['Default', 'form'],
            'existing_client' => false,
        ]);
        $resolver->setAllowedTypes('existing_client', 'bool');
    }

    #[Override]
    public function getBlockPrefix(): string
    {
        return 'client';
    }

    private function resolveDefaultCurrencyCode(): ?string
    {
        try {
            return $this->systemConfig->getCurrency()
                ->getCode();
        } catch (RuntimeException) {
            return null;
        }
    }
}
