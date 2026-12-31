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

namespace SolidInvoice\SettingsBundle\Twig\Components;

use Generator;
use SolidInvoice\CoreBundle\Response\FlashResponse;
use SolidInvoice\MailerBundle\Service\CentralizedEmailPolicy;
use SolidInvoice\SaasBundle\Service\SubscriptionService;
use SolidInvoice\SettingsBundle\Entity\Setting;
use SolidInvoice\SettingsBundle\Form\Type\SettingsType;
use SolidInvoice\SettingsBundle\Repository\SettingsRepository;
use SolidInvoice\SettingsBundle\SystemConfig;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentWithFormTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\TwigComponent\Attribute\ExposeInTemplate;
use Symfony\UX\TwigComponent\Attribute\PreMount;
use Throwable;
use function array_key_exists;
use function array_key_first;
use function str_replace;
use function trim;

/**
 * @see \SolidInvoice\SettingsBundle\Tests\Twig\Components\SettingsTest
 */
#[AsLiveComponent]
final class Settings extends AbstractController
{
    use DefaultActionTrait;
    use ComponentWithFormTrait;

    /**
     * @var array<string, string>
     */
    public array $settingIconMap = [
        'company' => 'building',
        'invoice' => 'file-invoice',
        'quote' => 'file-text-o',
        'email' => 'envelope',
        'payment' => 'credit-card',
        'tax' => 'balance-scale',
        'system' => 'cog',
    ];

    #[LiveProp(writable: true, onUpdated: 'onSectionChange', url: true)]
    public string $section = '';

    public function __construct(
        private readonly SettingsRepository $settingsRepository,
        private readonly PropertyAccessorInterface $propertyAccessor,
        private readonly ?SubscriptionService $subscriptionService = null,
        private readonly string $customDomainDnsRecord = '',
        private readonly ?CentralizedEmailPolicy $centralizedEmailPolicy = null,
        private readonly ?SystemConfig $systemConfig = null,
        #[Autowire('%env(bool:SOLIDINVOICE_ENABLE_DEVELOPER_FEATURES)%')]
        private readonly bool $developerFeaturesEnabled = true,
    ) {
    }

    #[ExposeInTemplate('custom_domain_dns_record')]
    public function getCustomDomainDnsRecord(): string
    {
        return $this->customDomainDnsRecord;
    }

    #[ExposeInTemplate('centralized_email_enabled')]
    public function isCentralizedEmailEnabled(): bool
    {
        return $this->centralizedEmailPolicy?->isCentralized() ?? false;
    }

    #[ExposeInTemplate('centralized_sender_display')]
    public function getCentralizedSenderDisplay(): string
    {
        if (! $this->centralizedEmailPolicy instanceof CentralizedEmailPolicy) {
            return '';
        }

        $companyName = trim((string) ($this->systemConfig?->get('system/company/company_name') ?? ''));

        return $this->centralizedEmailPolicy->formatCompanyFrom($companyName)->toString();
    }

    #[ExposeInTemplate('centralized_sender_address')]
    public function getCentralizedSenderAddress(): string
    {
        return $this->centralizedEmailPolicy?->getCentralSenderAddress() ?? 'factures@zfacture.ca';
    }

    #[ExposeInTemplate('centralized_platform_support')]
    public function getCentralizedPlatformSupport(): string
    {
        return $this->centralizedEmailPolicy?->getPlatformSupportSender()->toString() ?? 'ZFacture <support@zfacture.ca>';
    }

    #[ExposeInTemplate('centralized_transport_configured')]
    public function isCentralizedTransportConfigured(): bool
    {
        return $this->centralizedEmailPolicy?->isTransportConfigured() ?? false;
    }

    #[ExposeInTemplate('centralized_sender_verified')]
    public function isCentralizedSenderVerified(): bool
    {
        return $this->centralizedEmailPolicy?->isSenderDomainVerified() ?? false;
    }

    #[ExposeInTemplate('centralized_ready_to_send')]
    public function isCentralizedReadyToSend(): bool
    {
        return $this->centralizedEmailPolicy?->isReadyToSend() ?? false;
    }

    #[PreMount()]
    public function preMount(): void
    {
        $this->section = key($this->getAppSettings());
    }

    /**
     * @return array<string, string|bool>
     */
    #[ExposeInTemplate]
    public function getAppSettings(bool $useObject = false): array
    {
        $settings = [];

        // Ordered explicitly: this array is built by inserting keys in row order, so the row
        // order decides both the section tabs (and which one preMount() selects by default)
        // and the order of the fields within a section. A plain findAll() leaves that to the
        // database, and PostgreSQL gives no guarantee at all - an UPDATE relocates the row,
        // so simply saving a setting reshuffled the tabs.
        //
        // Ordering by the ULID id keeps the settings in creation order, which is the order
        // the config providers seed them in and the order the UI has always displayed.
        // Ordering by key would be alphabetical and would reorder the tabs.
        /** @var Setting $setting */
        foreach ($this->settingsRepository->findBy([], ['id' => 'ASC']) as $setting) {
            if (str_starts_with($setting->getKey(), 'system/automation/')) {
                continue; // Dedicated automation settings form owns these fields.
            }
            if (! $this->developerFeaturesEnabled && (str_starts_with($setting->getKey(), 'system/domain/') || $setting->getKey() === 'system/general/hide_powered_by')) {
                continue;
            }
            $path = '[' . str_replace('/', '][', $setting->getKey()) . ']';

            $value = $setting->getType() === CheckboxType::class ? $setting->getValue() === '1' : $setting->getValue();

            $this->propertyAccessor->setValue(
                $settings,
                $path,
                $useObject ? $setting : $value
            );
        }

        if ($this->isCentralizedEmailEnabled() && isset($settings['email']) && is_array($settings['email'])) {
            if (! array_key_exists('reply_to', $settings['email'])) {
                $fallbackEmail = trim((string) ($this->systemConfig?->get('system/company/contact_details/email') ?? ''));
                $fallbackValue = $fallbackEmail !== '' ? $fallbackEmail : null;
                $settings['email']['reply_to'] = $useObject
                    ? (new Setting())->setKey('email/reply_to')->setValue($fallbackValue)->setType(EmailType::class)
                    : $fallbackValue;
            }
        }

        return $settings;
    }

    /**
     * @return FormInterface<mixed>
     */
    protected function instantiateForm(): FormInterface
    {
        $isTrialSubscription = $this->subscriptionService?->isTrialSubscription() ?? false;
        $appSettings = $this->getAppSettings(false);
        $objectSettings = $this->getAppSettings(true);

        if (! isset($appSettings[$this->section])) {
            $this->section = (string) array_key_first($appSettings);
        }

        $sectionData = $appSettings[$this->section];
        $sectionObjects = $objectSettings[$this->section];

        if ($this->section === 'email' && $this->isCentralizedEmailEnabled() && is_array($sectionData) && is_array($sectionObjects)) {
            $sectionData = array_key_exists('reply_to', $sectionData) ? ['reply_to' => $sectionData['reply_to']] : [];
            $sectionObjects = array_key_exists('reply_to', $sectionObjects) ? ['reply_to' => $sectionObjects['reply_to']] : [];
        }

        return $this->createForm(
            SettingsType::class,
            $sectionData,
            [
                'settings' => $sectionObjects,
                'subscription_in_trial' => $isTrialSubscription,
            ]
        );
    }

    public function onSectionChange(): void
    {
        $this->resetForm();
    }

    private function getDataModelValue(): string
    {
        return 'norender|*';
    }

    /**
     * @throws Throwable
     */
    #[LiveAction]
    public function save(Request $request): RedirectResponse
    {
        $files = $request->files->all();

        if (isset($files['settings']['company']['logo'])) {
            $this->formValues['company']['logo'] = $files['settings']['company']['logo'];
        }

        $this->submitForm();

        $this->settingsRepository->store([$this->section => $this->getForm()->getData()]);

        $route = $this->generateUrl('_settings', ['section' => $this->section]);

        return new class($route) extends RedirectResponse implements FlashResponse {
            /**
             * @return Generator<string, string>
             */
            public function getFlash(): Generator
            {
                yield self::FLASH_SUCCESS => 'settings.saved.success';
            }
        };
    }
}
