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

namespace SolidInvoice\InvoiceBundle\Twig\Extension;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Override;
use SolidInvoice\CronBundle\Enum\ScheduleEndType;
use SolidInvoice\CronBundle\Enum\ScheduleRecurringType;
use SolidInvoice\InvoiceBundle\Entity\RecurringOptions;
use SolidInvoice\InvoiceBundle\Recurring\RecurringSchedule;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class RecurringOptionsExtension extends AbstractExtension
{
    public function __construct(
        private readonly RecurringSchedule $schedule,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * @return TwigFunction[]
     */
    #[Override]
    public function getFunctions(): array
    {
        return [
            new TwigFunction('recurring_frequency', $this->getRecurringFrequency(...)),
            new TwigFunction('recurring_occurrences', $this->schedule->getNextOccurrences(...)),
            new TwigFunction('recurring_end_date', $this->schedule->getEndDate(...)),
        ];
    }

    public function getRecurringFrequency(RecurringOptions $recurringOptions, bool $includeStartEndDates = true): string
    {
        $frequency = $this->schedule->getFrequency($recurringOptions);

        if ($frequency === '' || $frequency === '0') {
            return '';
        }

        $format = match ($recurringOptions->getType()) {
            ScheduleRecurringType::YEARLY => 'F Y',
            default => 'd F Y',
        };

        if (! $recurringOptions->hasEndType() || ! $includeStartEndDates) {
            return $frequency;
        }

        $start = $this->formatCalendarDate($recurringOptions->getRecurringInvoice()->getDateStart(), $format);
        $end = $this->formatCalendarDate($this->schedule->getEndDate($recurringOptions), $format);
        $count = $recurringOptions->getEndOccurrence() ?? 0;

        return $frequency . match ($recurringOptions->getEndType()) {
            ScheduleEndType::ON => $this->translator->trans('invoice.recurring.frequency.range', ['%start%' => $start, '%end%' => $end]),
            ScheduleEndType::AFTER => $this->translator->trans(
                $count === 1 ? 'invoice.recurring.frequency.range_one' : 'invoice.recurring.frequency.range_count',
                ['%start%' => $start, '%end%' => $end, '%count%' => $count],
            ),
            ScheduleEndType::NEVER => $this->translator->trans('invoice.recurring.frequency.from', ['%start%' => $start]),
        };
    }

    private function formatCalendarDate(?DateTimeInterface $date, string $format): string
    {
        return $date === null ? '' : CarbonImmutable::instance($date)->locale($this->translator->getLocale())->translatedFormat($format);
    }
}
