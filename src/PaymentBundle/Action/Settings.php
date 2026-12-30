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

namespace SolidInvoice\PaymentBundle\Action;

use SolidInvoice\PaymentBundle\Entity\PaymentMethod;
use SolidInvoice\PaymentBundle\Factory\PaymentFactories;
use SolidInvoice\PaymentBundle\Repository\PaymentMethodRepository;
use SolidInvoice\SaasBundle\Feature\Feature;
use SolidWorx\Platform\PlatformBundle\Feature\FeatureGate;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class Settings extends AbstractController
{
    public function __construct(
        private readonly FeatureGate $featureGate,
        private readonly ?PaymentFactories $factories = null,
        private readonly ?PaymentMethodRepository $repository = null,
        #[Autowire('%env(bool:SOLIDINVOICE_ENABLE_DEVELOPER_FEATURES)%')]
        private readonly bool $developerFeaturesEnabled = true,
    ) {
    }

    public function __invoke(?Request $request = null): Response
    {
        $selection = $request?->query->getString('selectedGateway', '') ?? '';
        if (! $this->developerFeaturesEnabled && $selection !== '') {
            $method = $this->repository?->findOneBy(['gatewayName' => $selection]);
            $offline = $method instanceof PaymentMethod ? $method->isOffline() : $this->factories?->isOffline($selection) === true;
            if (! $offline) {
                throw $this->createNotFoundException();
            }
        }

        if (! $this->featureGate->isEnabled(Feature::OnlinePayments->value)) {
            return $this->render('@SolidInvoicePayment/Settings/gated.html.twig');
        }

        return $this->render('@SolidInvoicePayment/Settings/index.html.twig');
    }
}
