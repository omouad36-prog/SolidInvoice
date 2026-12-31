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

namespace SolidInvoice\CoreBundle\Tests\Twig\Extension;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use SolidInvoice\CoreBundle\Twig\Extension\LocaleExtension;
use SolidInvoice\SettingsBundle\SystemConfig;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class CalendarDateFormattingTest extends TestCase
{
    public function testCanadianPilotCalendarDatesDoNotShiftToPreviousDay(): void
    {
        $config = $this->createStub(SystemConfig::class);
        $config->method('get')->willReturn('America/Toronto');
        $extension = new LocaleExtension(new RequestStack(), $config);
        $date = new DateTimeImmutable('2026-12-30', new DateTimeZone('UTC'));
        $due = new DateTimeImmutable('2027-01-29', new DateTimeZone('UTC'));

        $twig = new Environment(new ArrayLoader([
            'calendar' => "{{ issued|ca_calendar_date('iso') }}|{{ due|ca_calendar_date('iso') }}|{{ issued|ca_date('iso') }}",
        ]));
        $twig->addExtension($extension);

        self::assertSame('2026-12-30|2027-01-29|2026-12-29', $twig->render('calendar', ['issued' => $date, 'due' => $due]));
        self::assertSame('30 décembre 2026', $extension->formatCanadianCalendarDate($date, 'long', 'fr'));
        self::assertSame('January 29, 2027', $extension->formatCanadianCalendarDate($due, 'long', 'en'));
        self::assertSame('', $extension->formatCanadianCalendarDate(null, 'long', 'fr'));
        self::assertSame('Dec 30', $extension->formatCanadianCalendarDate($date, 'month_day', 'en'));
        self::assertStringStartsWith('30 déc', $extension->formatCanadianCalendarDate($date, 'month_day', 'fr'));
        self::assertStringStartsWith('29 déc', $extension->formatCanadianDate($date, 'month_day', 'fr'));
        self::assertSame('Jan 29', $extension->formatCanadianCalendarDate($due, 'month_day', 'en'));
        self::assertSame(
            '2026-12-30',
            $extension->formatCanadianCalendarDate(new DateTimeImmutable('2026-12-30', new DateTimeZone('Pacific/Auckland')), 'iso'),
        );
    }

    public function testCanadianPilotDueDayUsesCivilDaysNotElapsedHours(): void
    {
        $config = $this->createStub(SystemConfig::class);
        $config->method('get')->willReturn('America/Toronto');
        $extension = new LocaleExtension(new RequestStack(), $config);
        $due = new DateTimeImmutable('2026-12-30', new DateTimeZone('UTC'));

        self::assertSame(1, $extension->calendarDaysUntil($due, new DateTimeImmutable('2026-12-30T01:00:00Z')));
        self::assertSame(0, $extension->calendarDaysUntil($due, new DateTimeImmutable('2026-12-30T17:00:00Z')));
        self::assertSame(-1, $extension->calendarDaysUntil($due, new DateTimeImmutable('2026-12-31T17:00:00Z')));
        self::assertSame(
            30,
            $extension->calendarDaysUntil(new DateTimeImmutable('2027-01-29T00:00:00Z'), new DateTimeImmutable('2026-12-30T17:00:00Z')),
        );
    }
}
