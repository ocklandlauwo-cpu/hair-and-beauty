<?php

namespace App\Services\Sms;

use App\Models\Business;
use App\Models\SubscriptionEntry;
use App\Support\BusinessContext;
use App\Support\Subscription\AccessStatus;
use App\Support\Subscription\Entitlements;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * How many SMS a business may still send.
 *
 * Allowance: the plan's sms_per_month at the time of asking, renewed on the 1st (calendar
 * month in Africa/Dar_es_Salaam, no carry-over); used = allowance charges of messages created
 * this month. Top-ups: this business's non-voided `sms` add-ons with period_start <= today <=
 * period_end, oldest period_end first; each has quantity minus everything ever charged to it.
 * A voided or expired top-up drops out entirely (its unused part disappears, its charges stay).
 * Left never goes below zero.
 */
final class SmsBalance
{
    public const TIMEZONE = AccessStatus::TIMEZONE;

    /**
     * @param  list<array{entry_id: int, quantity: int, used: int, left: int, period_end: string}>  $topups
     */
    private function __construct(
        public readonly int $allowance,
        public readonly int $allowanceUsed,
        public readonly array $topups,
        public readonly int $left,
        public readonly bool $enabled,
    ) {}

    public static function for(Business $b, ?Carbon $now = null): self
    {
        $local = ($now ?? Carbon::now())->copy()->setTimezone(self::TIMEZONE);
        $today = $local->copy()->startOfDay();

        $allowance = max(0, (int) (Entitlements::for($b, $today)->plan()?->sms_per_month ?? 0));

        // created_at is stored in the app timezone; convert the local month bounds to it.
        $dbTz = config('app.timezone');
        $from = $local->copy()->startOfMonth()->setTimezone($dbTz)->format('Y-m-d H:i:s');
        $to = $local->copy()->startOfMonth()->addMonthNoOverflow()->setTimezone($dbTz)->format('Y-m-d H:i:s');

        $entries = SubscriptionEntry::where('business_id', $b->id)
            ->notVoided()
            ->where('type', 'addon')->where('addon_type', 'sms')
            ->where('period_start', '<=', $today->toDateString())
            ->where('period_end', '>=', $today->toDateString())
            ->orderBy('period_end')->orderBy('id')
            ->get(['id', 'addon_quantity', 'period_end']);

        [$allowanceUsed, $usedByEntry] = BusinessContext::run($b, function () use ($b, $from, $to, $entries) {
            $allowanceUsed = (int) DB::table('sms_charges as c')
                ->join('sms_messages as m', 'm.id', '=', 'c.sms_message_id')
                ->where('c.business_id', $b->id)
                ->where('c.source', 'allowance')
                ->where('m.created_at', '>=', $from)
                ->where('m.created_at', '<', $to)
                ->sum('c.segments');

            $usedByEntry = $entries->isEmpty() ? [] : DB::table('sms_charges')
                ->where('business_id', $b->id)
                ->whereIn('subscription_entry_id', $entries->pluck('id'))
                ->groupBy('subscription_entry_id')
                ->selectRaw('subscription_entry_id, sum(segments) AS used')
                ->pluck('used', 'subscription_entry_id')
                ->map(fn ($v) => (int) $v)
                ->all();

            return [$allowanceUsed, $usedByEntry];
        });

        $topups = $entries->map(function (SubscriptionEntry $e) use ($usedByEntry) {
            $quantity = (int) $e->addon_quantity;
            $used = $usedByEntry[$e->id] ?? 0;

            return [
                'entry_id' => $e->id,
                'quantity' => $quantity,
                'used' => $used,
                'left' => max(0, $quantity - $used),
                'period_end' => $e->period_end->format('Y-m-d'),
            ];
        })->values()->all();

        $left = max(0, $allowance - $allowanceUsed) + array_sum(array_column($topups, 'left'));

        $enabled = $allowance > 0
            && AccessStatus::for($b, $local)->isWritable()
            && app(BeemClient::class)->isConfigured();

        return new self($allowance, $allowanceUsed, $topups, $left, $enabled);
    }

    /** What is left of this month's allowance (never negative). */
    public function allowanceLeft(): int
    {
        return max(0, $this->allowance - $this->allowanceUsed);
    }

    public function toArray(): array
    {
        return [
            'allowance' => $this->allowance,
            'allowance_used' => $this->allowanceUsed,
            'topups' => $this->topups,
            'left' => $this->left,
            'enabled' => $this->enabled,
        ];
    }
}
