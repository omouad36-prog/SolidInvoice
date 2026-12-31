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

namespace SolidInvoice\PaymentBundle\Twig;

use Brick\Math\BigInteger;
use Doctrine\Persistence\ManagerRegistry;
use Override;
use SolidInvoice\ClientBundle\Entity\Client;
use SolidInvoice\CoreBundle\Locale\SupportedLocales;
use SolidInvoice\InvoiceBundle\Entity\Invoice;
use SolidInvoice\PaymentBundle\Entity\Payment;
use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\PaymentBundle\Gateway\HostedCardLink;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class PaymentExtension extends AbstractExtension
{
    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly ?RequestStack $requestStack = null,
    ) {
    }

    /**
     * @return TwigFunction[]
     */
    #[Override]
    public function getFunctions(): array
    {
        return [
            new TwigFunction('payment_enabled', function (string $method): bool {
                $paymentMethod = $this
                    ->registry
                    ->getRepository(PaymentMethod::class)
                    ->findOneBy(['gatewayName' => $method]);

                if (null === $paymentMethod) {
                    return false;
                }

                return $paymentMethod->isEnabled();
            }),
            new TwigFunction('payments_configured', fn (bool $includeInternal = true): int => $this
                ->registry
                ->getRepository(PaymentMethod::class)
                ->getTotalMethodsConfigured($includeInternal)),
            new TwigFunction('offline_payment_instructions', $this->getOfflinePaymentInstructions(...)),
            new TwigFunction('total_income', fn (Client $client): BigInteger => $this
                ->registry
                ->getRepository(Payment::class)
                ->getTotalIncomeForClient($client)),
            new TwigFunction('total_outstanding', fn (Client $client): BigInteger => $this
                ->registry
                ->getRepository(Invoice::class)
                ->getTotalOutstandingForClient($client)),
        ];
    }

    /**
     * Returns enabled offline payment methods with configured customer instructions
     * in the active (or specified) language for display on invoices and emails.
     *
     * @return list<array{
     *     name: string,
     *     gateway_name: string,
     *     recipient_email: ?string,
     *     bank_details: ?string,
     *     payment_terms: ?string,
     *     instructions: ?string
     * }>
     */
    public function getOfflinePaymentInstructions(?string $locale = null, ?Invoice $invoice = null): array
    {
        $activeLocale = SupportedLocales::normalize($locale ?? $this->requestStack?->getCurrentRequest()?->getLocale() ?? \Locale::getDefault());

        $criteria = ['enabled' => true, 'factoryName' => PaymentMethod::FACTORY_OFFLINE];
        if ($invoice !== null) {
            if ($invoice->getCompanyId() === null) {
                return [];
            }
            $criteria['company'] = $invoice->getCompany();
        }

        /** @var list<PaymentMethod> $methods */
        $methods = $this->registry->getRepository(PaymentMethod::class)->findBy($criteria, ['id' => 'ASC']);

        $result = [];

        foreach ($methods as $method) {
            if ($method->getGatewayName() === 'credit') {
                continue;
            }

            $config = $method->getConfig() ?? [];
            if (($config['show_on_invoice'] ?? '1') === '0') {
                continue;
            }

            if ($method->getGatewayName() === 'hosted_card') {
                // Never expose a reusable card link outside an eligible, known invoice.
                if ($invoice === null || $invoice->getCompanyId() === null || $invoice->getCurrency()->getCode() !== 'CAD'
                    || ! in_array($invoice->getStatusValue(), ['pending', 'overdue'], true) || ! $invoice->getBalance()->isPositive()
                    || ! $method->isInternal() || ($config['reusable_confirmed'] ?? null) !== '1') {
                    continue;
                }
                $provider = $this->cleanString($config['provider'] ?? null);
                $url = HostedCardLink::validate($provider, $config['payment_url'] ?? null);
                if ($url === null) {
                    continue;
                }
                $result[] = [
                    'name' => (string) $method->getName(),
                    'gateway_name' => 'hosted_card',
                    'recipient_email' => null,
                    'bank_details' => null,
                    'payment_terms' => null,
                    'instructions' => null,
                    'payment_url' => $url,
                    'provider' => $provider,
                ];
                continue;
            }

            $recipientEmail = $this->cleanString($config['recipient_email'] ?? null);
            // Never advertise incomplete Interac instructions or infer a payment address.
            if ($method->getGatewayName() === 'interac_etransfer' && ($recipientEmail === null || ! filter_var($recipientEmail, FILTER_VALIDATE_EMAIL))) {
                continue;
            }
            $bankDetails = $this->cleanString($config['bank_details'] ?? null);
            $paymentTerms = $this->cleanString($config['payment_terms'] ?? null);

            $instructionsFr = $this->cleanString($config['instructions_fr'] ?? null);
            $instructionsEn = $this->cleanString($config['instructions_en'] ?? null);
            $fallbackInstructions = $this->cleanString($config['instructions'] ?? null);

            $instructions = $activeLocale === 'fr'
                ? ($instructionsFr ?? $instructionsEn ?? $fallbackInstructions)
                : ($instructionsEn ?? $instructionsFr ?? $fallbackInstructions);

            if (
                $recipientEmail === null
                && $bankDetails === null
                && $paymentTerms === null
                && $instructions === null
            ) {
                continue;
            }

            $result[] = [
                'name' => (string) $method->getName(),
                'gateway_name' => (string) $method->getGatewayName(),
                'recipient_email' => $recipientEmail,
                'bank_details' => $bankDetails,
                'payment_terms' => $paymentTerms,
                'instructions' => $instructions,
            ];
        }

        return $result;
    }

    private function cleanString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
