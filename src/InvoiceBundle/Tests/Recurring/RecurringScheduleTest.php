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

namespace SolidInvoice\InvoiceBundle\Tests\Recurring;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use SolidInvoice\CronBundle\Enum\ScheduleEndType;
use SolidInvoice\CronBundle\Enum\ScheduleRecurringType;
use SolidInvoice\InvoiceBundle\Entity\RecurringInvoice;
use SolidInvoice\InvoiceBundle\Entity\RecurringOptions;
use SolidInvoice\InvoiceBundle\Recurring\RecurringSchedule;
use SolidInvoice\InvoiceBundle\Twig\Extension\RecurringOptionsExtension;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Component\Translation\Translator;
use function iterator_to_array;

final class RecurringScheduleTest extends TestCase
{
    #[DataProvider('getEndDateDataProvider')]
    public function testGetEndDate(RecurringOptions $options, ?string $expected): void
    {
        $scheduleFormatter = new RecurringSchedule(new Translator('en'), $this->createStub(ClockInterface::class));

        self::assertEquals($expected, $scheduleFormatter->getEndDate($options)?->format('Y-m-d'));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('getOccurrencesProvider')]
    public function testGetOccurrences(RecurringOptions $options, array $expected): void
    {
        $scheduleFormatter = new RecurringSchedule(new Translator('en'), new MockClock('2024-01-01'));

        $occurrences = array_map(static fn (DateTimeInterface $date) => $date->format('Y-m-d'), iterator_to_array($scheduleFormatter->getOccurrences($options)));

        self::assertSame($expected, $occurrences);
    }

    #[DataProvider('yearlyNextRunDates')]
    public function testYearlyNextRunDateIsAnchoredToStartDay(string $start, array $months, string $now, string $expected): void
    {
        $invoice = new RecurringInvoice()->setDateStart(CarbonImmutable::parse($start));
        $options = new RecurringOptions();
        $options->setRecurringInvoice($invoice);
        $options->setType(ScheduleRecurringType::YEARLY)->setDays($months)->setEndType(ScheduleEndType::NEVER);
        $schedule = new RecurringSchedule(new IdentityTranslator(), new MockClock($now));

        self::assertSame($expected, $schedule->getNextRunDate($options)?->format('Y-m-d'));
    }

    public static function yearlyNextRunDates(): iterable
    {
        yield ['2026-01-15', [1], '2027-01-01 09:00', '2027-01-15'];
        yield ['2026-01-15', [1], '2027-01-14 09:00', '2027-01-15'];
        yield ['2026-01-15', [1], '2027-01-15 09:00', '2027-01-15'];
        yield ['2026-01-15', [1], '2027-01-16 09:00', '2028-01-15'];
        yield ['2026-01-15', [1, 7], '2027-01-16 09:00', '2027-07-15'];
        yield ['2027-01-15', [1, 7], '2026-07-15 09:00', '2027-01-15'];
        yield ['2026-01-31', [2], '2027-01-31 09:00', '2027-02-28'];
        yield ['2026-01-31', [2], '2028-02-01 09:00', '2028-02-29'];
    }

    #[DataProvider('yearlyEndDates')]
    public function testYearlyScheduleEndsAfterActualOccurrence(string $start, array $months, int $count, string $expected): void
    {
        $invoice = new RecurringInvoice()->setDateStart(CarbonImmutable::parse($start));
        $options = new RecurringOptions();
        $options->setRecurringInvoice($invoice);
        $options->setType(ScheduleRecurringType::YEARLY)->setDays($months)->setEndType(ScheduleEndType::AFTER)->setEndOccurrence($count);
        $schedule = new RecurringSchedule(new IdentityTranslator(), new MockClock($expected.' 09:00'));

        self::assertSame($expected, $schedule->getEndDate($options)?->format('Y-m-d'));
        self::assertSame($expected, $schedule->getNextRunDate($options)?->format('Y-m-d'));
        $after = CarbonImmutable::parse($expected)->addDay();
        self::assertNull((new RecurringSchedule(new IdentityTranslator(), new MockClock($after)))->getNextRunDate($options));
    }

    public static function yearlyEndDates(): iterable
    {
        yield ['2026-03-15', [1], 1, '2027-01-15'];
        yield ['2026-03-15', [1, 7], 2, '2027-01-15'];
        yield ['2026-03-15', [1, 3, 7], 4, '2027-03-15'];
        yield ['2026-03-31', [2], 2, '2028-02-29'];
    }

    public function testYearlyEndDateBeforeAnchorDoesNotOfferAnInvoice(): void
    {
        $invoice = new RecurringInvoice()->setDateStart(CarbonImmutable::parse('2026-01-15'));
        $options = new RecurringOptions();
        $options->setRecurringInvoice($invoice);
        $options->setType(ScheduleRecurringType::YEARLY)->setDays([1])->setEndType(ScheduleEndType::ON)->setEndDate(CarbonImmutable::parse('2027-01-10'));
        $schedule = new RecurringSchedule(new IdentityTranslator(), new MockClock('2027-01-08 09:00'));
        self::assertNull($schedule->getNextRunDate($options));
    }

    #[DataProvider('weeklyFormDays')]
    public function testWeeklyFormDayMatchesCalendarAndFrenchLabel(int $day, string $name, string $expectedDate): void
    {
        $invoice = new RecurringInvoice()->setDateStart(CarbonImmutable::parse('2027-01-04'));
        $options = new RecurringOptions();
        $options->setRecurringInvoice($invoice);
        $options->setType(ScheduleRecurringType::WEEKLY)->setDays([$day])->setEndType(ScheduleEndType::NEVER);
        $translator = new Translator('fr');
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', __DIR__ . '/../../../../translations/messages.fr.yml', 'fr');
        $schedule = new RecurringSchedule($translator, new MockClock('2027-01-04 09:00'));
        self::assertSame($expectedDate, $schedule->getNextRunDate($options)?->format('Y-m-d'));
        self::assertStringContainsString($name, strtolower($schedule->getFrequency($options)));
    }

    public static function weeklyFormDays(): iterable
    {
        foreach (['lundi','mardi','mercredi','jeudi','vendredi','samedi','dimanche'] as $day => $name) {
            yield [$day, $name, CarbonImmutable::parse('2027-01-04')->addDays($day)->toDateString()];
        }
    }

    #[DataProvider('finiteScheduleCases')]
    public function testFiniteScheduleStopsAtActualLastOccurrence(ScheduleRecurringType $type, array $days, string $start, int $count, string $expected): void
    {
        $invoice = new RecurringInvoice()->setDateStart(CarbonImmutable::parse($start));
        $options = new RecurringOptions();
        $options->setRecurringInvoice($invoice);
        $options->setType($type)->setDays($days)->setEndType(ScheduleEndType::AFTER)->setEndOccurrence($count);
        $schedule = new RecurringSchedule(new IdentityTranslator(), new MockClock($expected.' 09:00'));
        self::assertSame($expected, $schedule->getEndDate($options)?->format('Y-m-d'));
        self::assertSame($expected, $schedule->getNextRunDate($options)?->format('Y-m-d'));
        $after = CarbonImmutable::parse($expected)->addDay();
        self::assertNull((new RecurringSchedule(new IdentityTranslator(), new MockClock($after)))->getNextRunDate($options));
        $all = iterator_to_array($schedule->getOccurrences($options, null, $count));
        self::assertCount($count, $all);
        self::assertSame($expected, end($all)->format('Y-m-d'));
    }

    public static function finiteScheduleCases(): iterable
    {
        yield 'daily once' => [ScheduleRecurringType::DAILY, [], '2027-01-15', 1, '2027-01-15'];
        yield 'daily three times' => [ScheduleRecurringType::DAILY, [], '2027-01-15', 3, '2027-01-17'];
        yield 'weekly starts midweek' => [ScheduleRecurringType::WEEKLY, [0, 4], '2027-01-06', 3, '2027-01-15'];
        yield 'monthly day 31 skips short months' => [ScheduleRecurringType::MONTHLY, [31], '2027-01-31', 3, '2027-05-31'];
        yield 'monthly starts after earlier chosen day' => [ScheduleRecurringType::MONTHLY, [1, 15], '2027-01-10', 3, '2027-02-15'];
    }

    public function testNoDailyInvoiceBeforeStartDate(): void
    {
        $invoice = new RecurringInvoice()->setDateStart(CarbonImmutable::parse('2027-01-15'));
        $options = new RecurringOptions();
        $options->setRecurringInvoice($invoice);
        $options->setType(ScheduleRecurringType::DAILY)->setEndType(ScheduleEndType::NEVER);
        $schedule = new RecurringSchedule(new IdentityTranslator(), new MockClock('2027-01-01'));
        self::assertSame('2027-01-15', $schedule->getNextRunDate($options)?->format('Y-m-d'));
    }

    public function testFrenchRecurringFrequencyAndCalendarDate(): void
    {
        $translator = new Translator('fr');
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', __DIR__ . '/../../../../translations/messages.fr.yml', 'fr');
        $schedule = new RecurringSchedule($translator, new MockClock('2026-12-30'));
        $extension = new RecurringOptionsExtension($schedule, $translator);

        $invoice = new RecurringInvoice()->setDateStart(CarbonImmutable::parse('2026-12-30', 'UTC'));
        $options = new RecurringOptions();
        $options->setRecurringInvoice($invoice);
        $options->setType(ScheduleRecurringType::MONTHLY);
        $options->setDays([30]);
        $options->setEndType(ScheduleEndType::NEVER);

        self::assertSame('Mensuelle', ScheduleRecurringType::MONTHLY->trans($translator, 'fr'));
        self::assertSame('Jamais', $translator->trans(ScheduleEndType::NEVER->formLabel()));
        self::assertSame('Tous les 30e du mois', $schedule->getFrequency($options));
        self::assertSame('Tous les 30e du mois à compter du 30 décembre 2026', $extension->getRecurringFrequency($options));
    }

    /**
     * @return iterable<array{options: RecurringOptions, expected: string|null}>
     */
    public static function getEndDateDataProvider(): iterable
    {
        // DAILY
        yield 'daily schedule ending after 10 occurrences' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::AFTER);
                $recurringOptions->setType(ScheduleRecurringType::DAILY);
                $recurringOptions->setEndOccurrence(10);

                return $recurringOptions;
            })(),
            'expected' => '2024-01-10',
        ];
        yield 'daily schedule ending on specific date' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::ON);
                $recurringOptions->setType(ScheduleRecurringType::DAILY);
                $recurringOptions->setEndDate(CarbonImmutable::parse('2024-01-15'));

                return $recurringOptions;
            })(),
            'expected' => '2024-01-15',
        ];
        yield 'never ending daily schedule' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::NEVER);
                $recurringOptions->setType(ScheduleRecurringType::DAILY);

                return $recurringOptions;
            })(),
            'expected' => null,
        ];

        // WEEKLY
        yield 'weekly schedule ending after 10 occurrences' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::AFTER);
                $recurringOptions->setType(ScheduleRecurringType::WEEKLY);
                $recurringOptions->setEndOccurrence(10);

                return $recurringOptions;
            })(),
            'expected' => '2024-03-04',
        ];
        yield 'weekly schedule ending after 5 occurrences' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::AFTER);
                $recurringOptions->setType(ScheduleRecurringType::WEEKLY);
                $recurringOptions->setEndOccurrence(5);

                return $recurringOptions;
            })(),
            'expected' => '2024-01-29',
        ];
        yield 'weekly schedule running on specific days after 10 occurrences' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::AFTER);
                $recurringOptions->setType(ScheduleRecurringType::WEEKLY);
                $recurringOptions->setEndOccurrence(10);
                $recurringOptions->setDays([0, 2, 4]);

                return $recurringOptions;
            })(),
            'expected' => '2024-01-22',
        ];
        yield 'weekly schedule running on specific days, ending on a specific date' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::ON);
                $recurringOptions->setType(ScheduleRecurringType::WEEKLY);
                $recurringOptions->setEndDate(CarbonImmutable::parse('2024-01-15'));

                return $recurringOptions;
            })(),
            'expected' => '2024-01-15',
        ];

        // MONTHLY
        yield 'monthly schedule ending after 10 occurrences' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::AFTER);
                $recurringOptions->setType(ScheduleRecurringType::MONTHLY);
                $recurringOptions->setEndOccurrence(10);

                return $recurringOptions;
            })(),
            'expected' => '2024-10-01',
        ];
        yield 'monthly schedule ending after 5 occurrences' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::AFTER);
                $recurringOptions->setType(ScheduleRecurringType::MONTHLY);
                $recurringOptions->setEndOccurrence(5);

                return $recurringOptions;
            })(),
            'expected' => '2024-05-01',
        ];
        yield 'monthly schedule running on specific days after 10 occurrences' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::AFTER);
                $recurringOptions->setType(ScheduleRecurringType::MONTHLY);
                $recurringOptions->setEndOccurrence(10);
                $recurringOptions->setDays([5, 15, 25]);

                return $recurringOptions;
            })(),
            'expected' => '2024-04-05',
        ];
        yield 'monthly schedule running on specific days, ending on a specific date' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::ON);
                $recurringOptions->setType(ScheduleRecurringType::MONTHLY);
                $recurringOptions->setEndDate(CarbonImmutable::parse('2024-01-15'));

                return $recurringOptions;
            })(),
            'expected' => '2024-01-15',
        ];

        // YEARLY
        yield 'yearly schedule ending after 10 occurrences' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::AFTER);
                $recurringOptions->setType(ScheduleRecurringType::YEARLY);
                $recurringOptions->setEndOccurrence(10);

                return $recurringOptions;
            })(),
            'expected' => '2033-01-01',
        ];
        yield 'yearly schedule ending after 5 occurrences' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::AFTER);
                $recurringOptions->setType(ScheduleRecurringType::YEARLY);
                $recurringOptions->setEndOccurrence(5);

                return $recurringOptions;
            })(),
            'expected' => '2028-01-01',
        ];
        yield 'yearly schedule running on specific days after 10 occurrences' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::AFTER);
                $recurringOptions->setType(ScheduleRecurringType::YEARLY);
                $recurringOptions->setEndOccurrence(10);
                $recurringOptions->setDays([3, 6, 9]);

                return $recurringOptions;
            })(),
            'expected' => '2027-03-01',
        ];
        yield 'yearly schedule ending on a specific date' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::ON);
                $recurringOptions->setType(ScheduleRecurringType::YEARLY);
                $recurringOptions->setEndDate(CarbonImmutable::parse('2024-01-15'));

                return $recurringOptions;
            })(),
            'expected' => '2024-01-15',
        ];
    }

    /**
     * @return iterable<array{options: RecurringOptions, expected: list<string>}>
     */
    public static function getOccurrencesProvider(): iterable
    {
        // DAILY
        yield 'daily schedule ending after 10 occurrences' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::AFTER);
                $recurringOptions->setType(ScheduleRecurringType::DAILY);
                $recurringOptions->setEndOccurrence(10);

                return $recurringOptions;
            })(),
            'expected' => [
                '2024-01-01',
                '2024-01-02',
                '2024-01-03',
                '2024-01-04',
                '2024-01-05',
                '2024-01-06',
                '2024-01-07',
                '2024-01-08',
                '2024-01-09',
                '2024-01-10',
            ],
        ];
        yield 'daily schedule ending on specific date' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::ON);
                $recurringOptions->setType(ScheduleRecurringType::DAILY);
                $recurringOptions->setEndDate(CarbonImmutable::parse('2024-01-15'));

                return $recurringOptions;
            })(),
            'expected' => [
                '2024-01-01',
                '2024-01-02',
                '2024-01-03',
                '2024-01-04',
                '2024-01-05',
                '2024-01-06',
                '2024-01-07',
                '2024-01-08',
                '2024-01-09',
                '2024-01-10',
                '2024-01-11',
            ],
        ];
        yield 'never ending daily schedule' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::NEVER);
                $recurringOptions->setType(ScheduleRecurringType::DAILY);

                return $recurringOptions;
            })(),
            'expected' => [
                '2024-01-01',
                '2024-01-02',
                '2024-01-03',
                '2024-01-04',
                '2024-01-05',
                '2024-01-06',
                '2024-01-07',
                '2024-01-08',
                '2024-01-09',
                '2024-01-10',
            ],
        ];

        // WEEKLY
        yield 'weekly schedule ending after 10 occurrences' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::AFTER);
                $recurringOptions->setType(ScheduleRecurringType::WEEKLY);
                $recurringOptions->setDays([0]);
                $recurringOptions->setEndOccurrence(10);

                return $recurringOptions;
            })(),
            'expected' => [
                '2024-01-01',
                '2024-01-08',
                '2024-01-15',
                '2024-01-22',
                '2024-01-29',
                '2024-02-05',
                '2024-02-12',
                '2024-02-19',
                '2024-02-26',
                '2024-03-04',
            ],
        ];
        yield 'weekly schedule ending after 5 occurrences' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::AFTER);
                $recurringOptions->setType(ScheduleRecurringType::WEEKLY);
                $recurringOptions->setDays([3]);
                $recurringOptions->setEndOccurrence(5);

                return $recurringOptions;
            })(),
            'expected' => [
                '2024-01-04',
                '2024-01-11',
                '2024-01-18',
                '2024-01-25',
                '2024-02-01',
            ],
        ];
        yield 'weekly schedule running on specific days after 10 occurrences' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::AFTER);
                $recurringOptions->setType(ScheduleRecurringType::WEEKLY);
                $recurringOptions->setEndOccurrence(10);
                $recurringOptions->setDays([0, 2, 4]);

                return $recurringOptions;
            })(),
            'expected' => [
                '2024-01-01',
                '2024-01-03',
                '2024-01-05',
                '2024-01-08',
                '2024-01-10',
                '2024-01-12',
                '2024-01-15',
                '2024-01-17',
                '2024-01-19',
                '2024-01-22',
            ],
        ];
        yield 'weekly schedule running on specific days, ending on a specific date' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::ON);
                $recurringOptions->setType(ScheduleRecurringType::WEEKLY);
                $recurringOptions->setDays([0, 2, 4]);
                $recurringOptions->setEndDate(CarbonImmutable::parse('2024-01-15'));

                return $recurringOptions;
            })(),
            'expected' => [
                '2024-01-01',
                '2024-01-03',
                '2024-01-05',
                '2024-01-08',
                '2024-01-10',
                '2024-01-12',
                '2024-01-15',
            ],
        ];

        // MONTHLY
        yield 'monthly schedule ending after 10 occurrences' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::AFTER);
                $recurringOptions->setType(ScheduleRecurringType::MONTHLY);
                $recurringOptions->setEndOccurrence(10);
                $recurringOptions->setDays([1, 3, 5]);

                return $recurringOptions;
            })(),
            'expected' => [
                '2024-01-01',
                '2024-01-03',
                '2024-01-05',
                '2024-02-01',
                '2024-02-03',
                '2024-02-05',
                '2024-03-01',
                '2024-03-03',
                '2024-03-05',
                '2024-04-01',
            ],
        ];
        yield 'monthly schedule ending after 5 occurrences' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::AFTER);
                $recurringOptions->setType(ScheduleRecurringType::MONTHLY);
                $recurringOptions->setEndOccurrence(5);
                $recurringOptions->setDays([12, 22]);

                return $recurringOptions;
            })(),
            'expected' => [
                '2024-01-12',
                '2024-01-22',
                '2024-02-12',
                '2024-02-22',
                '2024-03-12',
            ],
        ];
        yield 'monthly schedule running on specific days after 10 occurrences' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::AFTER);
                $recurringOptions->setType(ScheduleRecurringType::MONTHLY);
                $recurringOptions->setEndOccurrence(10);
                $recurringOptions->setDays([5, 15, 25]);

                return $recurringOptions;
            })(),
            'expected' => [
                '2024-01-05',
                '2024-01-15',
                '2024-01-25',
                '2024-02-05',
                '2024-02-15',
                '2024-02-25',
                '2024-03-05',
                '2024-03-15',
                '2024-03-25',
                '2024-04-05',
            ],
        ];
        yield 'monthly schedule running on specific days, ending on a specific date' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::ON);
                $recurringOptions->setType(ScheduleRecurringType::MONTHLY);
                $recurringOptions->setDays([5, 15, 25]);
                $recurringOptions->setEndDate(CarbonImmutable::parse('2024-01-15'));

                return $recurringOptions;
            })(),
            'expected' => [
                '2024-01-05',
                '2024-01-15',
            ],
        ];

        // YEARLY
        yield 'yearly schedule ending after 10 occurrences' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::AFTER);
                $recurringOptions->setType(ScheduleRecurringType::YEARLY);
                $recurringOptions->setEndOccurrence(10);
                $recurringOptions->setDays([3, 10]);

                return $recurringOptions;
            })(),
            'expected' => [
                '2024-03-01',
                '2024-10-01',
                '2025-03-01',
                '2025-10-01',
                '2026-03-01',
                '2026-10-01',
                '2027-03-01',
                '2027-10-01',
                '2028-03-01',
                '2028-10-01',
            ],
        ];
        yield 'yearly schedule ending after 5 occurrences' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::AFTER);
                $recurringOptions->setType(ScheduleRecurringType::YEARLY);
                $recurringOptions->setEndOccurrence(5);
                $recurringOptions->setDays([3, 10]);

                return $recurringOptions;
            })(),
            'expected' => [
                '2024-03-01',
                '2024-10-01',
                '2025-03-01',
                '2025-10-01',
                '2026-03-01',
            ],
        ];
        yield 'yearly schedule running on specific days after 10 occurrences' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::AFTER);
                $recurringOptions->setType(ScheduleRecurringType::YEARLY);
                $recurringOptions->setEndOccurrence(10);
                $recurringOptions->setDays([3, 6, 9]);

                return $recurringOptions;
            })(),
            'expected' => [
                '2024-03-01',
                '2024-06-01',
                '2024-09-01',
                '2025-03-01',
                '2025-06-01',
                '2025-09-01',
                '2026-03-01',
                '2026-06-01',
                '2026-09-01',
                '2027-03-01',
            ],
        ];
        yield 'yearly schedule ending on a specific date' => [
            'options' => (static function () {
                $recurringInvoice = new RecurringInvoice();
                $recurringInvoice->setDateStart(CarbonImmutable::parse('2024-01-01'));

                $recurringOptions = new RecurringOptions();
                $recurringOptions->setRecurringInvoice($recurringInvoice);

                $recurringOptions->setEndType(ScheduleEndType::ON);
                $recurringOptions->setType(ScheduleRecurringType::YEARLY);
                $recurringOptions->setDays([4]);
                $recurringOptions->setEndDate(CarbonImmutable::parse('2024-05-15'));

                return $recurringOptions;
            })(),
            'expected' => [
                '2024-04-01',
            ],
        ];
    }
}
