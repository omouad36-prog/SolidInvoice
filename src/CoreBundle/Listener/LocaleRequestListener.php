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

namespace SolidInvoice\CoreBundle\Listener;

use Carbon\Carbon;
use DateTimeZone;
use Locale;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Locale\SupportedLocales;
use SolidInvoice\SettingsBundle\SystemConfig;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Enum\UserSettingType;
use SolidInvoice\UserBundle\Repository\UserSettingRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Component\Uid\Ulid;
use Throwable;
use Twig\Environment;
use Twig\Extension\CoreExtension;

/**
 * Resolves the active bilingual locale (FR default, EN secondary) and applies
 * the business's configured Canadian timezone to Twig date rendering.
 */
final readonly class LocaleRequestListener implements EventSubscriberInterface
{
    public function __construct(
        private Security $security,
        private UserSettingRepository $userSettingRepository,
        private LocaleSwitcher $localeSwitcher,
        private CompanySelector $companySelector,
        private SystemConfig $systemConfig,
        private Environment $twig,
        #[Autowire('%env(SOLIDINVOICE_LOCALE)%')]
        private string $defaultLocale = SupportedLocales::DEFAULT_LOCALE,
        #[Autowire('%env(SOLIDINVOICE_DEFAULT_TIMEZONE)%')]
        private string $defaultTimezone = SupportedLocales::DEFAULT_TIMEZONE,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Run after Firewall (8) and CompanyEventSubscriber (7) so both user
            // and active company context are available.
            KernelEvents::REQUEST => ['onKernelRequest', 5],
            LoginSuccessEvent::class => 'onLoginSuccess',
        ];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if (! $user instanceof User) {
            return;
        }

        $request = $event->getRequest();
        $sessionLocale = $request->hasSession() ? $request->getSession()->get('_locale') : null;

        try {
            if (is_string($sessionLocale) && SupportedLocales::isSupported($sessionLocale)) {
                $normalized = SupportedLocales::normalize($sessionLocale);
                $this->userSettingRepository->saveSetting($user, UserSettingType::Locale, $normalized);
                $request->setLocale($normalized);
                $this->localeSwitcher->setLocale($normalized);

                return;
            }

            $setting = $this->userSettingRepository->getSetting($user, UserSettingType::Locale);
            $saved = $setting?->getValue();
            if (is_string($saved) && SupportedLocales::isSupported($saved)) {
                $normalized = SupportedLocales::normalize($saved);
                if ($request->hasSession()) {
                    $request->getSession()->set('_locale', $normalized);
                }
                $request->setLocale($normalized);
                $this->localeSwitcher->setLocale($normalized);
            }
        } catch (Throwable) {
            // Never block login if user settings table is unavailable
        }
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (! $event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $queryLang = $request->query->get('lang');
        $locale = $this->resolveLocale($queryLang, $request->hasSession() ? $request->getSession()->get('_locale') : null);
        // Landing links explicitly select a language. Keep that choice through
        // signup, login and password recovery links that have no lang parameter.
        if (is_string($queryLang) && SupportedLocales::isSupported($queryLang) && $request->hasSession()) {
            $request->getSession()->set('_locale', $locale);
        }

        $request->setLocale($locale);
        $this->localeSwitcher->setLocale($locale);

        if (class_exists(Locale::class)) {
            Locale::setDefault(SupportedLocales::toIcuLocale($locale));
        }

        Carbon::setLocale($locale);

        $this->applyCompanyTimezone();
    }

    private function resolveLocale(mixed $queryLang, mixed $sessionLocale): string
    {
        if (is_string($queryLang) && SupportedLocales::isSupported($queryLang)) {
            return SupportedLocales::normalize($queryLang);
        }

        if (is_string($sessionLocale) && SupportedLocales::isSupported($sessionLocale)) {
            return SupportedLocales::normalize($sessionLocale);
        }

        $user = $this->security->getUser();
        if ($user instanceof User) {
            try {
                $setting = $this->userSettingRepository->findOneBy([
                    'user' => $user,
                    'key' => UserSettingType::Locale,
                ]);

                if ($setting !== null && SupportedLocales::isSupported($setting->getValue())) {
                    return SupportedLocales::normalize($setting->getValue());
                }
            } catch (Throwable) {
                // Ignore during pre-install or schema bootstrap
            }
        }

        return SupportedLocales::normalize($this->defaultLocale);
    }

    private function applyCompanyTimezone(): void
    {
        $timezone = $this->defaultTimezone;

        if ($this->companySelector->getCompany() instanceof Ulid) {
            try {
                $configured = $this->systemConfig->get('system/company/timezone');
                if (is_string($configured) && $configured !== '' && in_array($configured, DateTimeZone::listIdentifiers(), true)) {
                    $timezone = $configured;
                }
            } catch (Throwable) {
                // Fallback to default Canadian timezone
            }
        }

        try {
            $core = $this->twig->getExtension(CoreExtension::class);
            $core->setTimezone($timezone);
        } catch (Throwable) {
            // Safe no-op if extension unavailable
        }
    }
}
