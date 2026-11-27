<?php

namespace App\Services\Platform;

use App\Models\Business;
use App\Models\Location;
use App\Models\SubscriptionEntry;
use App\Models\User;
use App\Support\BusinessContext;
use App\Support\Subscription\AccessStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The new-business wizard: business + (trial or first subscription entry) + central store
 * + shops + first admin, all-or-nothing.
 */
class CreateBusiness
{
    public const TRIAL_DAYS = 30; // including today

    /** @param array $data validated StoreBusinessRequest data */
    public function handle(array $data, ?User $actor): Business
    {
        // One transaction on the default connection (the same one BusinessContext sets its
        // GUCs on), so a failure anywhere also removes the businesses row.
        return DB::transaction(function () use ($data, $actor) {
            $today = Carbon::now(AccessStatus::TIMEZONE)->startOfDay();
            $isTrial = $data['start'] === 'trial';

            $business = Business::create([
                'name' => $data['name'],
                'slug' => $this->uniqueSlug($data['name']),
                'industry' => $data['industry'],
                'contact_phone' => $data['contact_phone'],
                'contact_email' => $data['contact_email'] ?? null,
                'owner_name' => $data['owner_name'],
                'address' => $data['address'] ?? null,
                'tin' => $data['tin'] ?? null,
                'plan_id' => $data['plan_id'],
                'trial_ends_at' => $isTrial ? $today->copy()->addDays(self::TRIAL_DAYS - 1)->toDateString() : null,
                'is_active' => true,
            ]);

            if (! $isTrial) {
                $this->recordFirstPayment($business, $data['payment'], $actor, $today);
            }

            // Business-scoped rows are created inside the new business's context (RLS WITH CHECK).
            // The inner transaction is a savepoint: on failure it rolls back first, so the
            // connection is usable again when run() restores the previous context, and only
            // then does the outer transaction roll back the business itself.
            BusinessContext::run($business, fn () => DB::transaction(function () use ($data) {
                Location::create(['name' => $data['store_name'], 'type' => 'store']);
                foreach ($data['shops'] as $shop) {
                    Location::create(['name' => $shop, 'type' => 'shop']);
                }

                User::create([
                    'name' => $data['admin']['name'],
                    'email' => $data['admin']['email'],
                    'phone' => $data['admin']['phone'] ?? null,
                    'password' => $data['admin']['password'],
                    'role' => 'admin',
                    'location_id' => null,
                    'is_active' => true,
                ]);
            }));

            return $business;
        });
    }

    private function recordFirstPayment(Business $business, array $payment, ?User $actor, Carbon $today): void
    {
        $start = isset($payment['period_start'])
            ? Carbon::parse($payment['period_start'], AccessStatus::TIMEZONE)->startOfDay()
            : $today->copy();
        $end = $payment['billing_cycle'] === 'annual'
            ? $start->copy()->addYearNoOverflow()->subDay()
            : $start->copy()->addMonthNoOverflow()->subDay();

        SubscriptionEntry::create([
            'business_id' => $business->id,
            'type' => 'subscription',
            'plan_id' => $business->plan_id,
            'billing_cycle' => $payment['billing_cycle'],
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'amount' => $payment['amount'],
            'payment_method' => $payment['payment_method'],
            'payment_reference' => $payment['payment_reference'] ?? null,
            'paid_at' => $payment['paid_at'],
            'created_by' => $actor?->id,
        ]);
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name), 70, '') ?: 'business';
        $base = rtrim($base, '-');
        $slug = $base;
        for ($i = 2; Business::where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }
}
