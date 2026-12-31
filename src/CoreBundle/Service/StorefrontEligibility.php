<?php

declare(strict_types=1);

namespace SolidInvoice\CoreBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Enum\CompanyAccessStatus;
use SolidInvoice\SettingsBundle\Entity\Setting;
use SolidInvoice\SettingsBundle\SystemConfig;

final readonly class StorefrontEligibility
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function allows(Company $company): bool
    {
        if ($company->getEffectiveAccessStatus() !== CompanyAccessStatus::Active) {
            return false;
        }

        // Company::$currency is a transient setup DTO property. Read the
        // persisted setting with an explicit tenant predicate. Do not call
        // SystemConfig::get(key, company), which switches the company selector.
        $setting = $this->em->getRepository(Setting::class)->findOneBy([
            'company' => $company,
            'key' => SystemConfig::CURRENCY_CONFIG_PATH,
        ]);

        return $setting instanceof Setting && $setting->getValue() === 'CAD';
    }
}
