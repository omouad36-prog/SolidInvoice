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

namespace SolidInvoice\SettingsBundle\Repository;

use Doctrine\Persistence\ManagerRegistry;
use InvalidArgumentException;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Repository\CompanyRepository;
use SolidInvoice\MailerBundle\Service\CentralizedEmailPolicy;
use SolidInvoice\SettingsBundle\Entity\Setting;
use SolidWorx\Platform\PlatformBundle\Repository\EntityRepository;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Throwable;
use function assert;
use function filter_var;
use function is_array;
use function trim;
use const FILTER_VALIDATE_EMAIL;

/**
 * @extends EntityRepository<Setting>
 */
class SettingsRepository extends EntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private readonly CompanySelector $companySelector,
        private readonly ?CentralizedEmailPolicy $centralizedEmailPolicy = null,
    ) {
        parent::__construct($registry, Setting::class);
    }

    /**
     * @param array<string, string> $settings
     *
     * @throws InvalidArgumentException|Throwable
     */
    public function store(array $settings): void
    {
        $settings = $this->flatten($settings);
        $entityManager = $this->getEntityManager();

        try {
            $entityManager->wrapInTransaction(function () use ($settings, $entityManager): void {
                foreach ($settings as $key => $value) {
                    if ($this->centralizedEmailPolicy?->isProtectedSettingKey($key) === true) {
                        continue;
                    }

                    if ('email/reply_to' === $key) {
                        $value = trim((string) $value);
                        if ($value !== '' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                            throw new InvalidArgumentException('Invalid Reply-To email address.');
                        }
                    }

                    if ('system/domain/custom_domain' === $key) {
                        $companyRepository = $this->getEntityManager()->getRepository(Company::class);
                        assert($companyRepository instanceof CompanyRepository);
                        $value = $companyRepository->updateCustomDomain(empty($value) ? null : $value);
                    }

                    $updated = $this->createQueryBuilder('s')
                        ->update()
                        ->set('s.value', ':val')
                        ->where('s.key = :key')
                        ->setParameter('key', $key)
                        ->setParameter('val', empty($value) ? null : $value)
                        ->getQuery()
                        ->execute();

                    if ('email/reply_to' === $key && $updated === 0) {
                        $companyId = $this->companySelector->getCompany();
                        if ($companyId !== null) {
                            $company = $entityManager->find(Company::class, $companyId);
                            if ($company instanceof Company) {
                                $setting = (new Setting())
                                    ->setKey('email/reply_to')
                                    ->setValue($value !== '' ? $value : null)
                                    ->setType(EmailType::class);
                                $setting->setCompany($company);
                                $entityManager->persist($setting);
                                $entityManager->flush();
                            }
                        }
                    }

                    if ('system/company/company_name' === $key) {
                        $this->getEntityManager()->getRepository(Company::class)->updateCompanyName($value);
                    }
                }
            });
        } finally {
            // Detach the entities, to not keep previous setting values
            $unitOfWork = $entityManager->getUnitOfWork();
            $entities = $unitOfWork->getIdentityMap()[Setting::class] ?? [];

            foreach ($entities as $entity) {
                $entityManager->detach($entity);
            }
        }
    }

    public function delete(string $key): void
    {
        $setting = $this->findOneBy(['key' => $key]);

        if ($setting === null) {
            return;
        }

        $this->getEntityManager()->remove($setting);
        $this->getEntityManager()->flush();
    }

    /**
     * @param array<string, mixed> $array
     * @return array<string, mixed>
     */
    private function flatten(array $array, string $prefix = ''): array
    {
        $result = [];

        foreach ($array as $key => $value) {
            if (is_array($value)) {
                $result = [...$result, ...$this->flatten($value, $prefix . $key . '/')];
            } else {
                $result[$prefix . $key] = $value;
            }
        }

        return $result;
    }

    public function getSetting(string $key, ?Company $company): ?Setting
    {
        $params = ['key' => $key];

        if ($company instanceof Company) {
            $this->companySelector->reset();
            $params['company'] = $company;
        }

        try {
            return $this->findOneBy($params);
        } finally {
            if ($company instanceof Company) {
                $this->companySelector->switchCompany($company->getId());
            }
        }
    }
}
