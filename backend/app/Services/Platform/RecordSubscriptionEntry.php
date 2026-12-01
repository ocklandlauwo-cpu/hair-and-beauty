<?php

namespace App\Services\Platform;

use App\Models\Business;
use App\Models\SubscriptionEntry;
use App\Models\User;
use App\Support\Subscription\AccessStatus;
use App\Support\Subscription\Entitlements;
use App\Support\Subscription\SubscriptionPeriod;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records a subscription payment, add-on or "add days" extension for a business, with the
 * period defaults from the spec (renewals stack on the current access end date).
 */
class RecordSubscriptionEntry
{
    /** @param array $data validated StoreSubscriptionEntryRequest data */
    public function handle(Business $business, array $data, User $actor): SubscriptionEntry
    {
        return DB::transaction(function () use ($business, $data, $actor) {
            // Serialise entries per business so two concurrent renewals can't both stack on the same end date.
            $business = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
            $today = SubscriptionPeriod::today();
            $endsAt = AccessStatus::endsAt($business);

            $attributes = match ($data['type']) {
                'subscription' => $this->subscription($data, $today, $endsAt),
                'addon' => $this->addon($data, $today, $endsAt),
                'extension' => $this->extension($data, $today, $endsAt),
            };

            $entry = SubscriptionEntry::create($attributes + [
                'business_id' => $business->id,
                'type' => $data['type'],
                'note' => $data['note'] ?? null,
                'created_by' => $actor->id,
            ]);

            if ($data['type'] === 'subscription') {
                $business->update(['plan_id' => $data['plan_id']]);
            }
            // Plan and add-ons feed the limits: drop any memoised entitlements.
            Entitlements::forget($business);

            return $entry;
        });
    }

    private function subscription(array $data, Carbon $today, ?Carbon $endsAt): array
    {
        // Later of today and the day after the current end, so an early renewal stacks.
        $default = $endsAt && $endsAt->gte($today) ? $endsAt->copy()->addDay() : $today->copy();
        $start = isset($data['period_start']) ? SubscriptionPeriod::parse($data['period_start']) : $default;
        $end = isset($data['period_end']) ? SubscriptionPeriod::parse($data['period_end']) : SubscriptionPeriod::end($start, $data['billing_cycle']);
        $this->assertPeriod($start, $end);

        return [
            'plan_id' => $data['plan_id'],
            'billing_cycle' => $data['billing_cycle'],
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
        ] + $this->payment($data);
    }

    private function addon(array $data, Carbon $today, ?Carbon $endsAt): array
    {
        // Valid for the current period by default; an expired business gets a one-day period (today).
        $start = isset($data['period_start']) ? SubscriptionPeriod::parse($data['period_start']) : $today->copy();
        $end = isset($data['period_end'])
            ? SubscriptionPeriod::parse($data['period_end'])
            : ($endsAt && $endsAt->gte($start) ? $endsAt->copy() : $start->copy());
        $this->assertPeriod($start, $end);

        return [
            'addon_type' => $data['addon_type'],
            'addon_quantity' => $data['addon_quantity'],
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
        ] + $this->payment($data);
    }

    private function extension(array $data, Carbon $today, ?Carbon $endsAt): array
    {
        // The N days count from the later of (endsAt + 1, today): start = base + 1, end = base + N.
        // An expired (or never-started) business therefore gets N days from today, not days in the past.
        $base = ($endsAt && $endsAt->gte($today)) ? $endsAt->copy() : $today->copy()->subDay();

        return [
            'period_start' => $base->copy()->addDay()->toDateString(),
            'period_end' => $base->copy()->addDays((int) $data['days'])->toDateString(),
            'amount' => 0,
        ];
    }

    /** Method and paid date are required by the request when amount > 0; optional for a free entry. */
    private function payment(array $data): array
    {
        return [
            'amount' => $data['amount'],
            'payment_method' => $data['payment_method'] ?? null,
            'payment_reference' => $data['payment_reference'] ?? null,
            'paid_at' => $data['paid_at'] ?? null,
        ];
    }

    private function assertPeriod(Carbon $start, Carbon $end): void
    {
        if ($end->lt($start)) {
            throw ValidationException::withMessages(['period_end' => 'The period end must be on or after the period start.']);
        }
    }
}
