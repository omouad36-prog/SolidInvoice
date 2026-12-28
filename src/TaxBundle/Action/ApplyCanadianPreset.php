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
use SolidInvoice\CoreBundle\Locale\SupportedLocales;
use SolidInvoice\TaxBundle\Canada\CanadianTaxPresets;
use SolidInvoice\TaxBundle\Entity\Tax;
use SolidInvoice\TaxBundle\Repository\TaxRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

final class ApplyCanadianPreset extends AbstractController
{
    public function __construct(
        private readonly TaxRepository $taxRepository,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function __invoke(Request $request): RedirectResponse
    {
        if (! $this->isCsrfTokenValid('canadian_tax_preset', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'tax.presets.canada.invalid_csrf');

            return $this->redirectToRoute('_tax_rates');
        }

        $code = (string) $request->request->get('preset', '');
        $preset = CanadianTaxPresets::get($code);

        if ($preset === null) {
            $this->addFlash('danger', 'tax.presets.canada.invalid_preset');

            return $this->redirectToRoute('_tax_rates');
        }

        $locale = SupportedLocales::normalize($request->getLocale());
        $existingTaxes = $this->taxRepository->findAll();
        $created = 0;

        foreach ($preset['rates'] as $rateDef) {
            $name = $locale === 'fr' ? $rateDef['name_fr'] : $rateDef['name_en'];

            $alreadyExists = false;
            foreach ($existingTaxes as $existing) {
                $existingName = $existing->getName();
                if (
                    ($existingName === $rateDef['name_fr'] || $existingName === $rateDef['name_en'])
                    && abs(((float) $existing->getRate()) - $rateDef['rate']) < 0.0001
                ) {
                    $alreadyExists = true;
                    break;
                }
            }

            if ($alreadyExists) {
                continue;
            }

            $tax = (new Tax())
                ->setName($name)
                ->setRate($rateDef['rate'])
                ->setType($rateDef['type'])
                ->setCategory($rateDef['category'])
                ->setCompound($rateDef['compound']);

            $this->entityManager->persist($tax);
            $existingTaxes[] = $tax;
            ++$created;
        }

        if ($created > 0) {
            $this->entityManager->flush();
            $this->addFlash('success', 'tax.presets.canada.applied');
        } else {
            $this->addFlash('info', 'tax.presets.canada.already_present');
        }

        return $this->redirectToRoute('_tax_rates');
    }
}
