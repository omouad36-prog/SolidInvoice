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

namespace SolidInvoice\CoreBundle\Twig\Extension;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use IntlDateFormatter;
use SolidInvoice\CoreBundle\Locale\SupportedLocales;
use SolidInvoice\CoreBundle\Security\PlatformOwnerChecker;
use SolidInvoice\SettingsBundle\SystemConfig;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Throwable;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class LocaleExtension extends AbstractExtension
{
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly SystemConfig $systemConfig,
        private readonly ?Security $security = null,
        private readonly ?PlatformOwnerChecker $platformOwnerChecker = null,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('supported_locales', static fn (): array => SupportedLocales::SUPPORTED),
            new TwigFunction('current_locale', $this->getCurrentLocale(...)),
            new TwigFunction('is_platform_owner', $this->isPlatformOwner(...)),
        ];
    }

    public function isPlatformOwner(): bool
    {
        if ($this->security === null || $this->platformOwnerChecker === null) {
            return false;
        }

        return $this->platformOwnerChecker->isPlatformOwner($this->security->getUser());
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('ca_date', $this->formatCanadianDate(...)),
            new TwigFilter('ca_calendar_date', $this->formatCanadianCalendarDate(...)),
            new TwigFilter('ca_calendar_days_until', $this->calendarDaysUntil(...)),
        ];
    }

    public function getCurrentLocale(): string
    {
        $requestLocale = $this->requestStack->getCurrentRequest()?->getLocale();
        if (is_string($requestLocale) && $requestLocale !== '') {
            return SupportedLocales::normalize($requestLocale);
        }

        return SupportedLocales::normalize(\Locale::getDefault());
    }

    /**
     * Format a date according to Canadian bilingual conventions in the business's timezone.
     */
    public function formatCanadianDate(?DateTimeInterface $date, string $format = 'long', ?string $locale = null): string
    {
        if (! $date instanceof DateTimeInterface) {
            return '';
        }

        $timezone = $this->resolveTimezone();
        $immutable = DateTimeImmutable::createFromInterface($date)->setTimezone(new DateTimeZone($timezone));

        return $this->formatDate($immutable, $format, $locale, $timezone);
    }

    /**
     * A SQL DATE is a civil year/month/day, not a timestamp. Preserve its
     * original calendar components even if Doctrine hydrates it at UTC midnight.
     */
    public function formatCanadianCalendarDate(?DateTimeInterface $date, string $format = 'long', ?string $locale = null): string
    {
        if (! $date instanceof DateTimeInterface) {
            return '';
        }

        return $this->formatDate($this->civilDateInUtc($date), $format, $locale, 'UTC');
    }

    /**
     * Count calendar days in the company's timezone, not elapsed 24-hour periods.
     * A document due on today's calendar date is not yet overdue.
     */
    public function calendarDaysUntil(DateTimeInterface $date, ?DateTimeInterface $now = null): int
    {
        $timezone = new DateTimeZone($this->resolveTimezone());
        $companyNow = $now instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($now)->setTimezone($timezone)
            : new DateTimeImmutable('now', $timezone);

        return (int) $this->civilDateInUtc($companyNow)->diff($this->civilDateInUtc($date))->format('%r%a');
    }

    private function civilDateInUtc(DateTimeInterface $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date->format('Y-m-d'), new DateTimeZone('UTC'));
    }

    private function formatDate(DateTimeImmutable $immutable, string $format, ?string $locale, string $timezone): string
    {
        $activeLocale = SupportedLocales::normalize($locale ?? $this->getCurrentLocale());

        if ($format === 'iso') {
            return $immutable->format('Y-m-d');
        }

        // Preserve the compact English dashboard convention, while using ICU
        // for localized French month abbreviations and correct word order.
        if ($format === 'month_day' && $activeLocale === 'en') {
            return $immutable->format('M j');
        }

        if (class_exists(IntlDateFormatter::class)) {
            $icuLocale = SupportedLocales::toIcuLocale($activeLocale);
            $dateType = match ($format) {
                'short' => IntlDateFormatter::SHORT,
                'medium' => IntlDateFormatter::MEDIUM,
                'weekday' => IntlDateFormatter::FULL,
                default => IntlDateFormatter::LONG,
            };

            $formatter = new IntlDateFormatter(
                $icuLocale,
                $dateType,
                IntlDateFormatter::NONE,
                $timezone,
            );

            if ($format === 'month_day') {
                $formatter->setPattern('d MMM');
            }

            $formatted = $formatter->format($immutable);
            if (is_string($formatted) && $formatted !== '') {
                return $formatted;
            }
        }

        return $immutable->format('Y-m-d');
    }

    private function resolveTimezone(): string
    {
        try {
            $configured = $this->systemConfig->get('system/company/timezone');
            if (is_string($configured) && $configured !== '' && in_array($configured, DateTimeZone::listIdentifiers(), true)) {
                return $configured;
            }
        } catch (Throwable) {
        }

        return SupportedLocales::DEFAULT_TIMEZONE;
    }
}
