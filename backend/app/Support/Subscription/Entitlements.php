<?php

namespace App\Support\Subscription;

use App\Models\Business;
use App\Models\Plan;
use App\Models\SubscriptionEntry;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\BusinessContext;
use Carbon\Carbon;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * What a business may use: plan features, ticked modules, and limits (plan
 * maximum plus active add-ons, with current usage). Add-ons count while today
 * (calendar date in Africa/Dar_es_Salaam) is within [period_start, period_end],
 * so an add-on stops counting the day after its period_end with no job.
 *
 * A business with no plan is treated as the cheapest active plan (features,
 * limits and the reported plan).
 *
 * Memoised in the request attribute `business_entitlements` only while an HTTP
 * request is being handled (the request has a route); console code, jobs and
 * code outside a request always build fresh. Writers of a business's plan,
 * modules or settings call forget() so later reads in the same request see
 * the change.
 */
final class Entitlements
{
    public const ATTRIBUTE = 'business_entitlements';

    public const LIMITS = ['shops', 'users', 'products'];

    /** Limit names reported per business type. */
    private const LIMITS_BY_TYPE = [
        'retail' => ['shops', 'users', 'products'],
        'vehicle' => ['vehicles', 'users'],
        'stationery' => ['shops', 'users', 'products'],
    ];

    public const DIRECT_PURCHASE_ROLES = ['admin', 'store_keeper', 'seller'];

    public const DEFAULT_DIRECT_PURCHASE_ROLES = ['admin', 'store_keeper'];

    /** Limit name → add-on type that raises it (products has none). */
    private const ADDON_FOR_LIMIT = ['shops' => 'branch', 'users' => 'user'];

    /** Limit name → plan column. */
    private const PLAN_COLUMN = ['shops' => 'max_shops', 'users' => 'max_users', 'products' => 'max_products', 'vehicles' => 'max_vehicles'];

    /** @var array<string, int>|null */
    private ?array $usage = null;

    /** @var Collection<int, Plan>|null active plans, cheapest first */
    private ?Collection $activePlans = null;

    /** @param array<string, int> $addons add-on type → active quantity */
    private function __construct(
        public readonly Business $business,
        private readonly ?Plan $plan,
        private readonly array $addons,
        /** SRS decision 2: during the trial, the smallest active plan of the type caps every limit. */
        private readonly ?Plan $trialCap = null,
    ) {}

    public static function for(Business $business, ?Carbon $today = null): self
    {
        if ($today !== null) {
            return self::build($business, $today);
        }

        $request = request();
        if ($request->route() === null) {
            return self::build($business, SubscriptionPeriod::today());
        }

        $cached = $request->attributes->get(self::ATTRIBUTE);
        if ($cached instanceof self && $cached->business->id === $business->id) {
            return $cached;
        }

        $entitlements = self::build($business, SubscriptionPeriod::today());
        $request->attributes->set(self::ATTRIBUTE, $entitlements);

        return $entitlements;
    }

    /**
     * The entitlements of $user's business, or null for a user without one
     * (the super admin) or a business that no longer exists.
     */
    public static function forUser(?User $user): ?self
    {
        if ($user === null || $user->business_id === null) {
            return null;
        }

        $request = request();
        if ($request->route() !== null) {
            $cached = $request->attributes->get(self::ATTRIBUTE);
            if ($cached instanceof self && $cached->business->id === (int) $user->business_id) {
                return $cached;
            }
        }

        $business = Business::withoutGlobalScopes()->find($user->business_id);

        return $business === null ? null : self::for($business);
    }

    /** Drops the memoised entitlements (of $business only, or any when null). */
    public static function forget(?Business $business = null): void
    {
        $request = request();
        $cached = $request->attributes->get(self::ATTRIBUTE);
        if ($cached instanceof self && ($business === null || $cached->business->id === $business->id)) {
            $request->attributes->remove(self::ATTRIBUTE);
        }
    }

    private static function build(Business $business, Carbon $today): self
    {
        $plan = $business->plan_id === null
            ? Plan::where('is_active', true)->where('business_type', $business->business_type ?? 'retail')->orderBy('monthly_price')->orderBy('id')->first()
            : Plan::find($business->plan_id);

        // SRS decision 2: a business that has never paid (trial, the grace after it, or extensions only)
        // gets the smallest plan's limits; the plan's own limits come with the first payment.
        $trialCap = null;
        if ($plan !== null && ! AccessStatus::hasEverPaid($business)) {
            $smallest = Plan::where('is_active', true)->where('business_type', $business->business_type ?? 'retail')
                ->orderBy('monthly_price')->orderBy('id')->first();
            $trialCap = $smallest !== null && $smallest->id !== $plan->id ? $smallest : null;
        }

        return new self($business, $plan, self::activeAddons($business, $today->toDateString()), $trialCap);
    }

    /**
     * Always queried: a preloaded subscriptionEntries relation may be filtered
     * differently by its caller, so it is not trusted.
     *
     * @return array<string, int>
     */
    private static function activeAddons(Business $business, string $today): array
    {
        $entries = SubscriptionEntry::where('business_id', $business->id)
            ->notVoided()->where('type', 'addon')
            ->where('period_start', '<=', $today)->where('period_end', '>=', $today)
            ->get(['type', 'addon_type', 'addon_quantity', 'period_start', 'period_end', 'voided_at']);

        $totals = [];
        foreach ($entries as $e) {
            /** @var SubscriptionEntry $e */
            if ($e->type !== 'addon' || $e->voided_at !== null || $e->period_start === null || $e->period_end === null) {
                continue;
            }
            // Dates are calendar dates; compare as Y-m-d strings so no timezone shift applies.
            if ($e->period_start->format('Y-m-d') <= $today && $today <= $e->period_end->format('Y-m-d')) {
                $totals[$e->addon_type] = ($totals[$e->addon_type] ?? 0) + (int) $e->addon_quantity;
            }
        }

        return $totals;
    }

    /** The business's plan, or the cheapest active plan when it has none; null only when no active plan exists. */
    public function plan(): ?Plan
    {
        return $this->plan;
    }

    /** The monthly SMS allowance: the plan's, capped like every limit until the first payment (SRS decision 2). */
    public function smsPerMonth(): int
    {
        $own = (int) ($this->plan?->sms_per_month ?? 0);

        return $this->trialCap === null ? $own : min($own, (int) ($this->trialCap->sms_per_month ?? 0));
    }

    /** @return string[] in Plan::FEATURES order; empty only when there is no active plan at all */
    public function features(): array
    {
        return array_values(array_intersect(Plan::FEATURES, $this->plan?->features ?? []));
    }

    /** @return string[] in Business::MODULES order */
    public function modules(): array
    {
        return array_values(array_intersect(Business::MODULES, $this->business->modules ?? []));
    }

    public function hasFeature(string $key): bool
    {
        return in_array($key, $this->features(), true);
    }

    public function hasModule(string $key): bool
    {
        return in_array($key, $this->modules(), true);
    }

    /** Name of the cheapest active plan that includes $feature, or null. */
    public function requiredPlanFor(string $feature): ?string
    {
        $this->activePlans ??= Plan::where('is_active', true)->where('business_type', $this->business->business_type ?? 'retail')->orderBy('monthly_price')->orderBy('id')->get(['id', 'name', 'features']);

        return $this->activePlans->first(fn (Plan $p) => in_array($feature, $p->features ?? [], true))?->name;
    }

    /** Throws a 403 plan_feature_locked response when the plan lacks $feature. */
    public function assertFeature(string $feature): void
    {
        if (! $this->hasFeature($feature)) {
            throw new HttpResponseException(self::featureLockedResponse($feature, $this->requiredPlanFor($feature)));
        }
    }

    /** Throws a 403 module_disabled response when $module is not ticked for the business. */
    public function assertModule(string $module): void
    {
        if (! $this->hasModule($module)) {
            throw new HttpResponseException(self::moduleDisabledResponse($module));
        }
    }

    public static function featureLockedResponse(string $feature, ?string $requiredPlan): JsonResponse
    {
        $on = $requiredPlan === null ? 'a higher plan' : "{$requiredPlan} plan";

        return response()->json([
            'code' => 'plan_feature_locked',
            'feature' => $feature,
            'required_plan' => $requiredPlan,
            'message' => "Available on {$on} — contact Biashara Kidigit.",
        ], 403);
    }

    public static function moduleDisabledResponse(string $module): JsonResponse
    {
        return response()->json([
            'code' => 'module_disabled',
            'module' => $module,
            'message' => 'This module is not enabled for your business.',
        ], 403);
    }

    /** @return array{max: ?int, used: int} max null = unlimited */
    public function limit(string $name): array
    {
        return ['max' => $this->max($name), 'used' => $this->usage()[$name]];
    }

    /** Recounts usage, so it reflects rows written earlier in the request (and after a row lock). */
    public function canAdd(string $name, int $n = 1): bool
    {
        $max = $this->max($name);

        return $max === null || $this->usage(fresh: true)[$name] + $n <= $max;
    }

    /** Throws a 422 plan_limit_reached response when $n more would exceed the limit. */
    public function assertCanAdd(string $name, int $n = 1): void
    {
        if ($this->canAdd($name, $n)) {
            return;
        }

        $max = $this->max($name);

        throw new HttpResponseException(response()->json([
            'code' => 'plan_limit_reached',
            'limit' => $name,
            'max' => $max,
            'used' => $this->usage()[$name],
            'message' => "Your plan allows {$max} {$name}. Contact Biashara Kidigit to add more.",
        ], 422));
    }

    /**
     * Locks the business row until the surrounding transaction ends, so limited writes of
     * one business run one at a time and each recounts after the previous one committed.
     * FOR NO KEY UPDATE conflicts with itself but not with the FK share locks that ordinary
     * inserts of the business's rows take, so sales and the like are never blocked by it.
     */
    public function lock(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Entitlements::lock() must run inside a transaction.');
        }

        DB::selectOne('SELECT id FROM businesses WHERE id = ? FOR NO KEY UPDATE', [$this->business->id]);
    }

    /** lock() then assertCanAdd(): the race-safe check for a create or reactivate path. */
    public function lockAndAssertCanAdd(string $name, int $n = 1): void
    {
        $this->lock();
        $this->assertCanAdd($name, $n);
    }

    /** "Over plan limit: {used}/{max} {name}" when usage (recounted) exceeds the limit, else null. */
    public function overLimitWarning(string $name): ?string
    {
        $max = $this->max($name);
        $used = $this->usage(fresh: true)[$name];

        return $max !== null && $used > $max ? "Over plan limit: {$used}/{$max} {$name}" : null;
    }

    /** @return string[] in DIRECT_PURCHASE_ROLES order */
    public function directPurchaseRoles(): array
    {
        $settings = $this->business->settings ?? [];
        $roles = array_key_exists('direct_purchase_roles', $settings) && is_array($settings['direct_purchase_roles'])
            ? $settings['direct_purchase_roles']
            : self::DEFAULT_DIRECT_PURCHASE_ROLES;

        return array_values(array_intersect(self::DIRECT_PURCHASE_ROLES, $roles));
    }

    public function toArray(): array
    {
        $features = $this->features();
        $locked = [];
        foreach (Plan::FEATURES as $feature) {
            if (! in_array($feature, $features, true)) {
                $locked[$feature] = $this->requiredPlanFor($feature);
            }
        }

        return [
            'plan' => $this->plan ? ['code' => $this->plan->code, 'name' => $this->plan->name] : null,
            'features' => $features,
            'modules' => $this->modules(),
            'limits' => $this->limits(),
            'direct_purchase_roles' => $this->directPurchaseRoles(),
            'locked' => (object) $locked,
            // Set during a trial on a bigger plan: limits are those of this (smallest) plan until the first payment.
            'trial_capped_to' => $this->trialCap?->name,
        ];
    }

    /** @return list<string> limit names that apply to a business type */
    public static function limitsFor(string $businessType): array
    {
        return self::LIMITS_BY_TYPE[$businessType] ?? self::LIMITS_BY_TYPE['retail'];
    }

    /** @return array<string, array{max: ?int, used: int}> */
    public function limits(): array
    {
        $names = self::limitsFor($this->business->business_type ?? 'retail');

        return array_combine($names, array_map(fn (string $name) => $this->limit($name), $names));
    }

    /** Plan maximum plus active add-ons; null = unlimited. With no plan at all (no active plan exists) only add-ons count. */
    private function max(string $name): ?int
    {
        if (! array_key_exists($name, self::PLAN_COLUMN)) {
            throw new InvalidArgumentException("Unknown limit [{$name}].");
        }

        $planMax = $this->plan ? $this->plan->{self::PLAN_COLUMN[$name]} : 0;
        if ($this->trialCap !== null) {
            // The lower of the two; null is unlimited.
            $cap = $this->trialCap->{self::PLAN_COLUMN[$name]};
            $planMax = $planMax === null ? $cap : ($cap === null ? $planMax : min((int) $planMax, (int) $cap));
        }
        if ($planMax === null) {
            return null;
        }

        $addon = self::ADDON_FOR_LIMIT[$name] ?? null;

        return (int) $planMax + ($addon ? ($this->addons[$addon] ?? 0) : 0);
    }

    /**
     * One query for all three counts. locations and products are RLS tables, so
     * the count runs in the business's context as admin (a seller would otherwise
     * see only their own shop); users has no RLS and is filtered by business_id.
     *
     * @return array<string, int>
     */
    private function usage(bool $fresh = false): array
    {
        if ($this->usage !== null && ! $fresh) {
            return $this->usage;
        }

        $counted = implode(', ', array_map(fn (string $s) => "'{$s}'", Vehicle::COUNTED));

        $row = BusinessContext::run($this->business, fn () => DB::selectOne("
            SELECT
                (SELECT count(*) FROM locations WHERE business_id = :b1 AND type = 'shop' AND is_active) AS shops,
                (SELECT count(*) FROM users WHERE business_id = :b2 AND is_active) AS users,
                (SELECT count(*) FROM products WHERE business_id = :b3) AS products,
                (SELECT count(*) FROM vehicles WHERE business_id = :b4 AND status IN ({$counted})) AS vehicles
        ", ['b1' => $this->business->id, 'b2' => $this->business->id, 'b3' => $this->business->id, 'b4' => $this->business->id]));

        return $this->usage = [
            'shops' => (int) $row->shops,
            'users' => (int) $row->users,
            'products' => (int) $row->products,
            'vehicles' => (int) $row->vehicles,
        ];
    }
}
