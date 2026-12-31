<?php

declare(strict_types=1);

namespace SolidInvoice\PaymentBundle\Form\Methods;

use SolidInvoice\PaymentBundle\Gateway\HostedCardLink;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/** @extends AbstractType<array<string, mixed>> */
final class HostedCard extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('provider', ChoiceType::class, [
            'label' => 'payment.hosted_card.provider',
            'choices' => ['Helcim' => 'helcim', 'Stripe' => 'stripe', 'Square' => 'square'],
            'placeholder' => 'payment.hosted_card.select_provider',
            'required' => false,
        ]);
        $builder->add('payment_url', UrlType::class, [
            'label' => 'payment.hosted_card.url',
            'help' => 'payment.hosted_card.url_help',
            'required' => false,
            'default_protocol' => null,
        ]);
        $builder->add('reusable_confirmed', ChoiceType::class, [
            'label' => 'payment.hosted_card.confirm',
            'help' => 'payment.hosted_card.confirm_help',
            'choices' => ['no' => '0', 'yes' => '1'],
            'empty_data' => '0',
            'required' => false,
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'constraints' => [new Assert\Callback(static function (mixed $data, ExecutionContextInterface $context): void {
                if (! is_array($data) || HostedCardLink::validate(is_string($data['provider'] ?? null) ? $data['provider'] : null, $data['payment_url'] ?? null) === null) {
                    $context->buildViolation('payment.hosted_card.invalid_url')->atPath('[payment_url]')->addViolation();
                }
                if (! is_array($data) || ($data['reusable_confirmed'] ?? null) !== '1') {
                    $context->buildViolation('payment.hosted_card.confirm_required')->atPath('[reusable_confirmed]')->addViolation();
                }
            })],
        ]);
    }
}
