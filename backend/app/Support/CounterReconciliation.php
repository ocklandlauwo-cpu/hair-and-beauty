<?php

namespace App\Support;

use App\Models\Asset;
use App\Models\Business;
use App\Models\MachineReading;
use Illuminate\Support\Facades\DB;

/**
 * Machine counter reconciliation (stationery P2-2), per machine, counter and day:
 *
 *   actual      = closing − opening
 *   accounted   = paid clicks (the day's non-reverted service lines linked to this machine and
 *                 counter, at this machine's shop: units × clicks per unit) + wastage pages + internal use
 *   unaccounted = actual − accounted
 *   value       = max(unaccounted, 0) × page price (the lowest price of the active services on it)
 *
 * A gap beyond the business tolerance needs the owner's review, and so does internal use beyond it
 * (internal use closes a gap, so the owner sees a large claim even when the totals balance). Reviewed readings keep the
 * figures frozen at review time. A variance is potential revenue, not proof of theft.
 */
final class CounterReconciliation
{
    public const TOLERANCE_SETTING = 'counter_tolerance';

    public const DEFAULT_TOLERANCE = 10;

    public static function tolerance(Business $business): int
    {
        return (int) ($business->settings[self::TOLERANCE_SETTING] ?? self::DEFAULT_TOLERANCE);
    }

    /** @return array<string, mixed> the figures and status of $reading (open, ok, needs_review, reviewed) */
    public static function figures(MachineReading $reading, Asset $asset, int $tolerance): array
    {
        if ($reading->reviewed_at !== null) {
            return $reading->reviewed_figures + ['status' => 'reviewed'];
        }
        $date = $reading->reading_date->toDateString();
        $paid = self::paidClicks($asset, $reading->counter, $date);
        $wastage = self::wastagePages($asset, $reading->counter, $date);
        $pagePrice = self::pagePrice($asset, $reading->counter);
        $accounted = $paid + $wastage + $reading->internal_use;

        if ($reading->closing === null) {
            return [
                'actual' => null, 'paid' => $paid, 'wastage' => $wastage, 'internal_use' => $reading->internal_use,
                'accounted' => $accounted, 'unaccounted' => null, 'page_price' => $pagePrice, 'value' => null, 'status' => 'open',
            ];
        }
        $actual = $reading->closing - $reading->opening;
        $unaccounted = $actual - $accounted;

        return [
            'actual' => $actual, 'paid' => $paid, 'wastage' => $wastage, 'internal_use' => $reading->internal_use,
            'accounted' => $accounted, 'unaccounted' => $unaccounted, 'page_price' => $pagePrice,
            'value' => $pagePrice === null ? null : number_format(max($unaccounted, 0) * (float) $pagePrice, 2, '.', ''),
            'status' => abs($unaccounted) > $tolerance || $reading->internal_use > $tolerance ? 'needs_review' : 'ok',
        ];
    }

    /** Clicks paid for on $date: units of the service lines on this machine and counter, at its shop. */
    public static function paidClicks(Asset $asset, string $counter, string $date): int
    {
        return (int) DB::table('sale_services as ss')
            ->join('sales as s', 's.id', '=', 'ss.sale_id')
            ->join('services as sv', 'sv.id', '=', 'ss.service_id')
            ->where('sv.asset_id', $asset->id)->where('sv.counter', $counter)
            ->where('s.location_id', $asset->location_id)
            ->where('s.is_reverted', false)
            ->whereDate('s.sale_date', $date)
            ->sum(DB::raw('ss.quantity * sv.clicks_per_unit'));
    }

    /** Approved (not reversed) wastage pages on this machine and counter that day (P2-3). */
    public static function wastagePages(Asset $asset, string $counter, string $date): int
    {
        return (int) DB::table('wastage_entries')
            ->where('asset_id', $asset->id)->where('counter', $counter)
            ->where('status', 'approved')->whereDate('entry_date', $date)
            ->sum('pages');
    }

    /** The lowest price among the active services on this machine and counter, or null when none. */
    public static function pagePrice(Asset $asset, string $counter): ?string
    {
        $price = DB::table('services')->where('asset_id', $asset->id)->where('counter', $counter)->where('is_active', true)->min('price');

        return $price === null ? null : number_format((float) $price, 2, '.', '');
    }

    /** The last closing of this machine's counter before $date, or null. */
    public static function lastClosing(Asset $asset, string $counter, string $date): ?int
    {
        $closing = MachineReading::where('asset_id', $asset->id)->where('counter', $counter)
            ->where('reading_date', '<', $date)->whereNotNull('closing')
            ->orderByDesc('reading_date')->value('closing');

        return $closing === null ? null : (int) $closing;
    }
}
