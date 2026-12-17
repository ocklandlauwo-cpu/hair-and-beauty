<?php

namespace App\Services\Rent;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Pure rent calculation (no DB): splits an agreement into periods, prices them, allocates payments
 * oldest-due-first and totals arrears. All money is integer cents; dates are Y-m-d strings in the
 * business time zone (the caller converts).
 */
class RentSchedule
{
    /**
     * @param  list<array{id:int, effective_from:string, frequency:string, amount_cents:int, due_weekday:?int, due_day?:?int, grace_days:int}>  $terms  ascending by effective_from
     *                                                    (monthly: amount_cents is one full month; due_day 1-31, the month's last day when past it)
     * @param  array<string, true>  $pausedDays
     * @param  ?int  $capCents  rent-to-own: instalments stop once their sum reaches this (contract total minus
     *                          purchase deposit); the last one carries only the remainder and no period follows.
     *                          Paused days carry no dues, so they push the schedule later, never raise the total.
     * @return array{periods: list<array>, totals: array}
     */
    public static function build(array $terms, string $startsOn, ?string $endsOn, array $pausedDays, int $paidCents, string $today, ?int $capCents = null): array
    {
        $periods = self::periods($terms, $startsOn, $endsOn, $today);

        foreach ($periods as &$p) {
            $p['paused_days'] = self::countPaused($p['start'], $p['end'], $pausedDays);
            // The amount is for a full period of `length` days (1, 7, or the month's 28-31): part periods are pro-rated.
            $p['due_cents'] = self::roundToShilling($p['amount_cents'] * ($p['days'] - $p['paused_days']), $p['length']);
            $p['paid_cents'] = 0;
            unset($p['frequency'], $p['amount_cents'], $p['length']);
        }
        unset($p);

        $scheduled = 0;
        $capReached = false;
        if ($capCents !== null) {
            $kept = [];
            foreach ($periods as $p) {
                if ($scheduled >= $capCents) {
                    break;
                }
                $p['due_cents'] = min($p['due_cents'], $capCents - $scheduled);
                $scheduled += $p['due_cents'];
                $kept[] = $p;
            }
            $periods = $kept;
            $capReached = $scheduled >= $capCents;
        }

        // Allocate payments oldest-due-first over the periods already due; leftover goes to the current one.
        $left = $paidCents;
        $current = null;
        foreach ($periods as $i => &$p) {
            if ($p['due_on'] > $today) {
                $p['status'] = 'current';
                $current = $i;

                continue;
            }
            if ($p['due_cents'] === 0) {
                $p['status'] = 'paused';

                continue;
            }
            $p['paid_cents'] = min($left, $p['due_cents']);
            $left -= $p['paid_cents'];
            $p['status'] = match (true) {
                $p['paid_cents'] === $p['due_cents'] => 'paid',
                $p['paid_cents'] > 0 => 'partial',
                default => 'unpaid',
            };
        }
        unset($p);
        if ($current !== null) {
            $periods[$current]['paid_cents'] = $left;
        }

        $totals = self::totals($periods, $paidCents, $today);
        if ($capCents !== null) {
            $totals += [
                'cap_cents' => $capCents,
                'scheduled_cents' => $scheduled,
                'cap_reached' => $capReached,
                'remaining_cents' => max(0, $capCents - $paidCents),
                'overpaid_cents' => max(0, $paidCents - $capCents),
                'last_period_end' => $periods === [] ? null : $periods[count($periods) - 1]['end'],
            ];
        }

        return ['periods' => array_map(self::shape(...), $periods), 'totals' => $totals];
    }

    /** Period dates per term segment, up to the period containing today and never past endsOn. */
    private static function periods(array $terms, string $startsOn, ?string $endsOn, string $today): array
    {
        $periods = [];
        $count = count($terms);
        for ($i = 0; $i < $count; $i++) {
            $term = $terms[$i];
            $segStart = max($term['effective_from'], $startsOn);
            $segEnd = $i + 1 < $count ? self::addDays($terms[$i + 1]['effective_from'], -1) : null;
            if ($endsOn !== null && ($segEnd === null || $endsOn < $segEnd)) {
                $segEnd = $endsOn;
            }

            $start = $segStart;
            while (($segEnd === null || $start <= $segEnd) && $start <= $today) {
                [$end, $length] = match ($term['frequency']) {
                    'weekly' => [self::nextWeekday($start, (int) $term['due_weekday']), 7],
                    'monthly' => self::monthlyPeriod($start, (int) $term['due_day']),
                    default => [$start, 1],
                };
                if ($segEnd !== null && $end > $segEnd) {
                    $end = $segEnd;
                }
                $periods[] = [
                    'term_id' => $term['id'], 'start' => $start, 'end' => $end, 'due_on' => $end,
                    'days' => self::daysBetween($start, $end) + 1, 'grace_days' => (int) $term['grace_days'],
                    'frequency' => $term['frequency'], 'amount_cents' => (int) $term['amount_cents'], 'length' => $length,
                ];
                $start = self::addDays($end, 1);
            }
            if ($start > $today) {
                break;
            }
        }

        return $periods;
    }

    private static function totals(array $periods, int $paidCents, string $today): array
    {
        $dueToDate = 0;
        $pastGrace = 0;
        $oldest = null;
        foreach ($periods as $p) {
            if ($p['due_on'] <= $today) {
                $dueToDate += $p['due_cents'];
            }
            if (self::addDays($p['due_on'], $p['grace_days']) < $today) {
                $pastGrace += $p['due_cents'];
            }
            if ($oldest === null && in_array($p['status'], ['partial', 'unpaid'], true)) {
                $oldest = $p;
            }
        }

        $daysOverdue = $oldest !== null && self::addDays($oldest['due_on'], $oldest['grace_days']) < $today
            ? self::daysBetween($oldest['due_on'], $today)
            : 0;

        return [
            'due_to_date_cents' => $dueToDate,
            'paid_cents' => $paidCents,
            'arrears_cents' => max(0, $pastGrace - $paidCents),
            'credit_cents' => max(0, $paidCents - $dueToDate),
            'days_overdue' => $daysOverdue,
            'oldest_unpaid_due_on' => $oldest['due_on'] ?? null,
        ];
    }

    private static function shape(array $p): array
    {
        return [
            'term_id' => $p['term_id'], 'start' => $p['start'], 'end' => $p['end'], 'due_on' => $p['due_on'],
            'days' => $p['days'], 'paused_days' => $p['paused_days'], 'due_cents' => $p['due_cents'],
            'paid_cents' => $p['paid_cents'], 'status' => $p['status'], 'grace_days' => $p['grace_days'],
        ];
    }

    /** numerator / divisor cents, rounded half-up to whole shillings (non-negative), back in cents. */
    private static function roundToShilling(int $numerator, int $divisor): int
    {
        return intdiv(2 * $numerator + 100 * $divisor, 200 * $divisor) * 100;
    }

    private static function countPaused(string $start, string $end, array $pausedDays): int
    {
        $n = 0;
        for ($d = $start; $d <= $end; $d = self::addDays($d, 1)) {
            if (isset($pausedDays[$d])) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * A monthly period from $start: its due date (the first due date on or after $start) and its natural
     * length, the days from the previous due date (not counted) to this one.
     *
     * @return array{0: string, 1: int}
     */
    private static function monthlyPeriod(string $start, int $dueDay): array
    {
        $d = self::date($start);
        $due = self::dueInMonth((int) $d->format('Y'), (int) $d->format('n'), $dueDay);
        if ($due < $start) {
            $next = $d->modify('first day of next month');
            $due = self::dueInMonth((int) $next->format('Y'), (int) $next->format('n'), $dueDay);
        }
        $prev = self::date($due)->modify('first day of previous month');
        $prevDue = self::dueInMonth((int) $prev->format('Y'), (int) $prev->format('n'), $dueDay);

        return [$due, self::daysBetween($prevDue, $due)];
    }

    /** Day $dueDay of a month, or the month's last day when the month is shorter. */
    public static function dueInMonth(int $year, int $month, int $dueDay): string
    {
        $last = (int) self::date(sprintf('%04d-%02d-01', $year, $month))->format('t');

        return sprintf('%04d-%02d-%02d', $year, $month, min($dueDay, $last));
    }

    /** The due date $months months after the monthly due date $due (same due day, clamped). */
    public static function addMonths(string $due, int $months, int $dueDay): string
    {
        $m = self::date($due)->modify('first day of this month')->modify("+{$months} months");

        return self::dueInMonth((int) $m->format('Y'), (int) $m->format('n'), $dueDay);
    }

    /** First date on or after $from whose ISO weekday is $weekday. */
    private static function nextWeekday(string $from, int $weekday): string
    {
        $dow = (int) self::date($from)->format('N');

        return self::addDays($from, ($weekday - $dow + 7) % 7);
    }

    private static function addDays(string $date, int $days): string
    {
        return self::date($date)->modify(($days >= 0 ? '+' : '').$days.' days')->format('Y-m-d');
    }

    private static function daysBetween(string $from, string $to): int
    {
        return (int) self::date($from)->diff(self::date($to))->format('%r%a');
    }

    private static function date(string $ymd): DateTimeImmutable
    {
        return new DateTimeImmutable($ymd, new DateTimeZone('UTC'));
    }
}
