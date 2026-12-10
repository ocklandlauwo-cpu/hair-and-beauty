<?php

namespace App\Services\Sms;

use App\Models\Business;
use App\Support\BusinessContext;
use App\Support\GrossProfit;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The sales summary SMS: which period is due and its text.
 *
 * A period is due from 07:00 (Africa/Dar_es_Salaam) after it ends: daily → yesterday, weekly →
 * last Monday–Sunday (due Mondays), monthly → last month (due on the 1st). Before 07:00 on the
 * due day the previous period is still the latest.
 */
final class SalesSummary
{
    public const FREQUENCIES = ['off', 'daily', 'weekly', 'monthly'];

    public const DUE_HOUR = 7;

    /**
     * The latest period of $frequency that is due at $now, or null when the frequency is off/unknown.
     *
     * @return array{key: string, from: Carbon, to: Carbon, label: string}|null
     */
    public static function periodFor(string $frequency, Carbon $now): ?array
    {
        $local = $now->copy()->setTimezone(SmsBalance::TIMEZONE);
        // Before 07:00 the day is treated as the previous day for "what has become due".
        $day = $local->copy()->startOfDay();
        if ($local->hour < self::DUE_HOUR) {
            $day->subDay();
        }

        switch ($frequency) {
            case 'daily':
                $from = $day->copy()->subDay();

                return ['key' => 'daily:'.$from->format('Y-m-d'), 'from' => $from, 'to' => $from->copy(), 'label' => $from->format('D j M')];

            case 'weekly':
                $from = $day->copy()->startOfWeek(Carbon::MONDAY)->subWeek();
                $to = $from->copy()->addDays(6);
                $label = $from->month === $to->month
                    ? $from->format('j').'–'.$to->format('j M')
                    : $from->format('j M').'–'.$to->format('j M');

                return ['key' => 'weekly:'.$from->format('Y-m-d'), 'from' => $from, 'to' => $to, 'label' => $label];

            case 'monthly':
                $from = $day->copy()->startOfMonth()->subMonthNoOverflow();

                return ['key' => 'monthly:'.$from->format('Y-m'), 'from' => $from, 'to' => $from->copy()->endOfMonth()->startOfDay(), 'label' => $from->format('M Y')];

            default:
                return null;
        }
    }

    /**
     * `{Business}: {period} Sales TZS {total} ({count} sales), profit TZS {profit}. Top shop: {shop}.`
     * Sales = total_amount (already net of the discount, as the dashboard sums it) of non-reverted sales in the period; profit as the
     * dashboard computes it. The top shop is left out for a business with one active shop, or
     * when nothing was sold.
     *
     * @param  array{key: string, from: Carbon, to: Carbon, label: string}  $period
     */
    public static function text(Business $b, array $period): string
    {
        $from = $period['from']->toDateString();
        $to = $period['to']->toDateString();

        [$total, $count, $profit, $topShop] = BusinessContext::run($b, function () use ($b, $from, $to) {
            $inPeriod = fn ($q) => $q->where('sales.business_id', $b->id)
                ->where('sales.is_reverted', false)
                ->whereBetween('sales.sale_date', [$from, $to]);

            $totals = DB::table('sales')->tap($inPeriod)
                ->selectRaw('COALESCE(SUM(sales.total_amount), 0) AS total, COUNT(*) AS n')
                ->first();

            $profit = GrossProfit::sum($inPeriod);

            $shops = DB::table('locations')->where('business_id', $b->id)->where('type', 'shop')->where('is_active', true)->count();

            $topShop = null;
            if ($shops > 1 && (int) $totals->n > 0) {
                $topShop = DB::table('sales')->tap($inPeriod)
                    ->join('locations as l', fn ($j) => $j->on('l.id', '=', 'sales.location_id')->on('l.business_id', '=', 'sales.business_id'))
                    ->where('l.type', 'shop')->where('l.is_active', true)
                    ->groupBy('l.id', 'l.name')
                    ->orderByRaw('SUM(sales.total_amount) DESC')
                    ->orderBy('l.name')
                    ->value('l.name');
            }

            return [(float) $totals->total, (int) $totals->n, $profit, $topShop];
        });

        $text = sprintf(
            '%s: %s Sales TZS %s (%d sales), profit TZS %s.',
            $b->displayName(), $period['label'], self::money($total), $count, self::money($profit),
        );

        return $topShop === null ? $text : "{$text} Top shop: {$topShop}.";
    }

    private static function money(float $amount): string
    {
        $formatted = number_format($amount, 0, '.', ',');

        return $formatted === '-0' ? '0' : $formatted;
    }
}
