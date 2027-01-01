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

namespace SolidInvoice\InvoiceBundle\Recurring;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\Unit;
use Carbon\WeekDay;
use DateTimeImmutable;
use DateTimeInterface;
use Exception;
use Illuminate\Support\Arr;
use NumberFormatter;
use Psr\Clock\ClockInterface;
use SolidInvoice\CronBundle\Enum\ScheduleRecurringType;
use SolidInvoice\InvoiceBundle\Entity\RecurringOptions;
use Symfony\Contracts\Translation\TranslatorInterface;
use function max;
use function min;

/**
 * @see \SolidInvoice\InvoiceBundle\Tests\Recurring\RecurringScheduleTest
 */
readonly class RecurringSchedule
{
    public function __construct(
        private TranslatorInterface $translator,
        private ClockInterface $clock
    ) {
    }

    /**
     * @return iterable<CarbonInterface>
     * @throws Exception
     */
    public function getNextOccurrences(RecurringOptions $options, int $limit = 10): iterable
    {
        yield from $this->getOccurrences($options, $this->clock->now(), $limit);
    }

    /**
     * @return iterable<CarbonInterface>
     * @throws Exception
     */
    public function getOccurrences(RecurringOptions $options, ?DateTimeInterface $startDate = null, int $limit = 10): iterable
    {
        $scheduleStart = $options->getRecurringInvoice()->getDateStart();
        $start = CarbonImmutable::instance($startDate ?? $scheduleStart)->startOfDay();
        if ($scheduleStart instanceof DateTimeInterface && $start->toDateString() < $scheduleStart->format('Y-m-d')) {
            $start = CarbonImmutable::parse($scheduleStart->format('Y-m-d'), $start->getTimezone())->startOfDay();
        }
        $totalOccurrence = 0;

        $endDate = $this->getEndDate($options);
        if ($endDate instanceof CarbonInterface && $start->toDateString() > $endDate->toDateString()) {
            return;
        }

        $finiteEnd = $options->getEndType()->isAfter() && $endDate instanceof CarbonInterface
            ? CarbonImmutable::parse($endDate->toDateString(), $start->getTimezone())
            : null;
        $dates = match ($options->getType()) {
            ScheduleRecurringType::DAILY => $start->range($finiteEnd ?? $start->addDays($limit), Unit::Day->interval()),
            ScheduleRecurringType::WEEKLY => $start->range($finiteEnd ?? $start->addWeeks($limit)),
            ScheduleRecurringType::MONTHLY => $start->range($finiteEnd ?? $start->addMonths($limit)),
            ScheduleRecurringType::YEARLY => $this->getMonthlyDates($options, $start, $options->getEndOccurrence() ?? $limit),
        };

        foreach ($dates as $date) {
            if ($endDate instanceof CarbonInterface && $date->toDateString() > $endDate->toDateString()) {
                break;
            }

            if (match ($options->getType()) {
                ScheduleRecurringType::DAILY => true,
                ScheduleRecurringType::WEEKLY => in_array($date->dayOfWeekIso - 1, $options->getDays(), true),
                ScheduleRecurringType::MONTHLY => in_array($date->day, $options->getDays(), true),
                ScheduleRecurringType::YEARLY => in_array($date->month, $options->getDays(), true),
            }) {
                yield $date;

                ++$totalOccurrence;
            }

            if ($totalOccurrence === $limit && $options->getEndType()->isNever()) {
                break;
            }

            if (($totalOccurrence === $options->getEndOccurrence() || $totalOccurrence === $limit) && $options->getEndType()->isAfter()) {
                break;
            }
        }
    }

    /**
     * One date per month on the start day's number; short months use the last day.
     * @return iterable<CarbonImmutable>
     */
    private function getMonthlyDates(RecurringOptions $options, CarbonImmutable $from, int $years): iterable
    {
        $scheduleStart = $options->getRecurringInvoice()->getDateStart();
        $day = (int) ($scheduleStart?->format('j') ?? $from->day);
        for ($i = 0; $i <= $years * 12; ++$i) {
            $date = $this->onDayOfMonth($from->startOfMonth()->addMonths($i), $day);
            if ($date->greaterThanOrEqualTo($from)) {
                yield $date;
            }
        }
    }

    /**
     * Compute the last valid yearly occurrence starting from the schedule, not today.
     */
    private function getLastYearlyDate(RecurringOptions $options, CarbonImmutable $start): CarbonImmutable
    {
        $offsets = array_unique(array_map(static fn ($month): int => ((int) $month - $start->month + 12) % 12, $options->getDays())) ?: [0];
        sort($offsets);
        $previousOccurrences = max(1, (int) $options->getEndOccurrence()) - 1;
        $years = intdiv($previousOccurrences, count($offsets));

        return $this->onDayOfMonth($start->startOfMonth()->addMonths($years * 12 + $offsets[$previousOccurrences % count($offsets)]), $start->day);
    }

    private function onDayOfMonth(CarbonImmutable $month, int $day): CarbonImmutable
    {
        return $month->setDay(min($day, $month->daysInMonth));
    }

    /**
     * @throws Exception
     */
    public function getNextRunDate(RecurringOptions $options): ?CarbonInterface
    {
        foreach ($this->getNextOccurrences($options) as $occurrence) {
            return $occurrence;
        }

        return null;
    }

    public function getEndDate(RecurringOptions $options): ?CarbonInterface
    {
        $scheduleEndType = $options->getEndType();

        if ($scheduleEndType->isNever()) {
            return null;
        }

        if ($scheduleEndType->isOn()) {
            if (! $options->getEndDate() instanceof DateTimeImmutable) {
                return null;
            }

            // @TODO: Calculate the last day that the schedule needs to run
            // E.G The schedule is set to run weekly on Wednesday, but the end date is set to a Sunday.
            // This should then return the last Wednesday that the schedule should run
            return CarbonImmutable::instance($options->getEndDate());
        }

        $start = CarbonImmutable::instance($options->getRecurringInvoice()->getDateStart());

        $occurrences = max(1, (int) $options->getEndOccurrence());

        return match ($options->getType()) {
            ScheduleRecurringType::DAILY => $start->addDays($occurrences - 1),
            ScheduleRecurringType::WEEKLY => $this->getLastWeeklyDate($options, $start, $occurrences),
            ScheduleRecurringType::MONTHLY => $this->getLastMonthlyDate($options, $start, $occurrences),
            ScheduleRecurringType::YEARLY => $this->getLastYearlyDate($options, $start),
        };
    }

    private function getLastWeeklyDate(RecurringOptions $options, CarbonImmutable $start, int $count): CarbonImmutable
    {
        $weekday = $start->dayOfWeekIso - 1;
        $offsets = array_unique(array_map(static fn ($day): int => ((int) $day - $weekday + 7) % 7, $options->getDays())) ?: [0];
        sort($offsets);
        $previous = $count - 1;

        return $start->addDays(7 * intdiv($previous, count($offsets)) + $offsets[$previous % count($offsets)]);
    }

    private function getLastMonthlyDate(RecurringOptions $options, CarbonImmutable $start, int $remaining): CarbonImmutable
    {
        $days = array_values(array_unique(array_filter($options->getDays(), static fn ($day): bool => (int) $day >= 1 && (int) $day <= 31))) ?: [$start->day];
        sort($days);
        $month = $start->startOfMonth();
        foreach ($days as $day) {
            if ($day >= $start->day && $day <= $month->daysInMonth && --$remaining === 0) {
                return $month->setDay($day);
            }
        }

        // Gregorian calendar repeats every 400 years. Skip complete cycles to
        // avoid a linear loop over arbitrarily long user-entered schedules.
        $perCycle = 0;
        foreach ($days as $day) {
            $perCycle += match ((int) $day) {
                29 => 4497,
                30 => 4400,
                31 => 2800,
                default => 4800,
            };
        }
        $cycles = intdiv($remaining - 1, $perCycle);
        $remaining -= $cycles * $perCycle;
        $month = $month->addMonthsNoOverflow(1 + $cycles * 4800);
        while (true) {
            foreach ($days as $day) {
                if ($day <= $month->daysInMonth && --$remaining === 0) {
                    return $month->setDay($day);
                }
            }
            $month = $month->addMonthNoOverflow();
        }
    }

    public function getFrequency(RecurringOptions $options): string
    {
        if (! $options->hasType()) {
            return '';
        }

        $formatter = new NumberFormatter($this->translator->getLocale(), NumberFormatter::ORDINAL);
        $join = $this->translator->trans('invoice.recurring.frequency.join');

        if (! $options->getType()->isDaily() && $options->getDays() === []) {
            return '';
        }

        return match ($options->getType()) {
            ScheduleRecurringType::DAILY => $this->translator->trans('invoice.recurring.frequency.daily'),
            ScheduleRecurringType::WEEKLY => $this->translator->trans('invoice.recurring.frequency.weekly', [
                '%days%' => Arr::join(array_map(fn (WeekDay $day): string => $this->translator->trans('invoice.recurring.days.' . strtolower($day->name)), array_map(static fn ($day): WeekDay => WeekDay::from(((int) $day + 1) % 7), $options->getDays())), ', ', $join),
            ]),
            ScheduleRecurringType::MONTHLY => $this->translator->trans('invoice.recurring.frequency.monthly', [
                '%days%' => Arr::join(array_map(static fn ($day): string => (string) $formatter->format((int) $day), $options->getDays()), ', ', $join),
            ]),
            ScheduleRecurringType::YEARLY => $this->translator->trans('invoice.recurring.frequency.yearly', [
                '%months%' => Arr::join(array_map(fn ($month): string => CarbonImmutable::create(null, $month)?->locale($this->translator->getLocale())->translatedFormat('F') ?? '', $options->getDays()), ', ', $join),
            ]),
        };
    }
}
