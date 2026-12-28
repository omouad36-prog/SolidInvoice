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

namespace SolidInvoice\TaxBundle\Action;

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\SettingsBundle\Entity\Setting;
use SolidInvoice\SettingsBundle\Repository\SettingsRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

final class ToggleTaxExempt extends AbstractController
{
    public function __construct(
        private readonly SettingsRepository $settingsRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(Request $request): RedirectResponse
    {
        if (! $this->isCsrfTokenValid('toggle_tax_exempt', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'tax.presets.canada.invalid_csrf');

            return $this->redirectToRoute('_tax_rates');
        }

        $exempt = $request->request->getBoolean('tax_exempt');
        $setting = $this->settingsRepository->findOneBy(['key' => 'system/tax/exempt']);

        if (! $setting instanceof Setting) {
            $setting = new Setting();
            $setting->setKey('system/tax/exempt');
            $setting->setDescription('settings.tax.exempt.description');
            $setting->setType(CheckboxType::class);
            $setting->setDefaultValue('0');
            $this->entityManager->persist($setting);
        }

        $setting->setValue($exempt ? '1' : '0');
        $this->entityManager->flush();

        $this->addFlash('success', $exempt ? 'tax.exempt.enabled_flash' : 'tax.exempt.disabled_flash');

        return $this->redirectToRoute('_tax_rates');
    }
}
