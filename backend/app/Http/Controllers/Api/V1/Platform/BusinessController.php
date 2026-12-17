<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Api\V1\Platform\Concerns\RefusesVehicleBusiness;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Platform\StoreBusinessRequest;
use App\Http\Requests\Api\V1\Platform\UpdateBusinessRequest;
use App\Models\Business;
use App\Models\Location;
use App\Models\SubscriptionEntry;
use App\Models\User;
use App\Services\Platform\CreateBusiness;
use App\Services\Sms\SmsBalance;
use App\Support\BusinessContext;
use App\Support\DuplicateUser;
use App\Support\Subscription\AccessStatus;
use App\Support\Subscription\Entitlements;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BusinessController extends Controller
{
    use RefusesVehicleBusiness;

    private const STATUSES = [
        AccessStatus::INACTIVE, AccessStatus::TRIAL, AccessStatus::ACTIVE, AccessStatus::GRACE, AccessStatus::READ_ONLY,
    ];

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'expiring_within' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'type' => ['nullable', Rule::in(Business::TYPES)],
        ]);

        $rows = Business::query()
            ->with(['plan:id,code,name', 'subscriptionEntries' => fn ($q) => $q->notVoided()])
            ->withCount('users')
            ->when($filters['type'] ?? null, fn ($q, $type) => $q->where('business_type', $type))
            ->orderBy('name')
            ->get()
            ->map(fn (Business $b) => $this->summary($b))
            ->when($filters['status'] ?? null, fn ($c, $status) => $c->where('access.status', $status))
            // Grace businesses are already past their end date and the most urgent to chase.
            ->when(isset($filters['expiring_within']), fn ($c) => $c->filter(fn (array $row) => $row['access']['status'] === AccessStatus::GRACE
                || (in_array($row['access']['status'], [AccessStatus::TRIAL, AccessStatus::ACTIVE], true)
                    && $row['access']['days_left'] !== null
                    && $row['access']['days_left'] >= 0
                    && $row['access']['days_left'] <= (int) $filters['expiring_within'])))
            ->values();

        return response()->json(['data' => $rows]);
    }

    public function show(Business $business): JsonResponse
    {
        $business->load(['plan:id,code,name', 'subscriptionEntries' => fn ($q) => $q->notVoided()])->loadCount('users');

        // users has no RLS; skip the business scope so the (null) platform context cannot hide rows.
        $users = User::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'phone', 'role', 'is_active']);
        // can_impersonate: the "Log in as" choices (built-in Administrators first; see ImpersonationController).
        $eligible = ImpersonationController::eligibleAdmins($business)[0]->pluck('id')->all();
        $users = $users->map(fn (User $u) => $u->only(['id', 'name', 'email', 'phone', 'role', 'is_active'])
            + ['can_impersonate' => in_array($u->id, $eligible, true)]);

        // locations is RLS-protected: read it inside the business's context.
        $locations = BusinessContext::run($business, fn () => Location::orderBy('type')->orderBy('name')
            ->get(['id', 'name', 'type', 'is_active'])
            ->map->only(['id', 'name', 'type', 'is_active']));

        $entries = SubscriptionEntry::where('business_id', $business->id)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get()
            ->map(fn (SubscriptionEntry $e) => $e->toPlatformArray());

        return response()->json(['data' => $this->summary($business) + [
            'sms' => SmsBalance::for($business)->toArray(),
            'email' => $business->contact_email,
            'address' => $business->address,
            'tin' => $business->tin,
            'trial_ends_at' => $business->trial_ends_at?->toDateString(),
            'users' => $users,
            'locations' => $locations,
            'entries' => $entries,
            'modules' => $business->modules ?? [],
            'limits' => Entitlements::for($business)->limits(),
            // SRS decision 5: the one SMS pack the Add add-on form sells.
            'sms_pack' => config('billing.sms_pack'),
        ]]);
    }

    public function store(StoreBusinessRequest $request, CreateBusiness $create): JsonResponse
    {
        // Two wizards racing: the loser of a slug race retries once (a new slug is picked); the loser of
        // an admin email / phone race gets the same 422 as the duplicate check.
        try {
            $business = $create->handle($request->validated(), $request->user());
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), 'businesses_slug_unique')) {
                throw DuplicateUser::toValidation($e, 'admin.');
            }
            $business = $create->handle($request->validated(), $request->user());
        }

        // No limit here (the plan was just chosen), but say so when the shops exceed it.
        $warning = $business->isVehicle() ? null : Entitlements::for($business)->overLimitWarning('shops');

        return response()->json(['data' => ['id' => $business->id]] + ($warning === null ? [] : ['warning' => $warning]), 201);
    }

    public function update(UpdateBusinessRequest $request, Business $business): JsonResponse
    {
        $business->update($request->validated());

        return response()->json(['data' => $this->summary($this->fresh($business))]);
    }

    public function setActive(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate(['is_active' => ['required', 'boolean']]);
        $business->update(['is_active' => (bool) $data['is_active']]);

        return response()->json(['data' => $this->summary($this->fresh($business))]);
    }

    /**
     * Changes the plan directly (Super Admin): an active plan of the business's own type. Dates and
     * payments do not move; a payment recorded later sets the plan again, as it always has.
     */
    public function setPlan(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'plan_id' => ['required', 'integer', Rule::exists('plans', 'id')
                ->where('is_active', true)
                ->where('business_type', $business->business_type ?? 'retail')],
        ], ['plan_id.exists' => 'Choose an active plan for this type of business.']);

        $business->update(['plan_id' => (int) $data['plan_id']]);
        Entitlements::forget($business);

        return response()->json(['data' => $this->summary($this->fresh($business))]);
    }

    /** Replaces the business's ticked modules (Super Admin). */
    public function setModules(Request $request, Business $business): JsonResponse
    {
        if ($business->isVehicle()) {
            return $this->typeMismatch();
        }

        $data = $request->validate([
            'modules' => ['present', 'array'],
            'modules.*' => ['string', 'distinct', Rule::in(Business::MODULES)],
        ]);

        // Stored in canonical order so the business sees a stable list.
        $business->update(['modules' => array_values(array_intersect(Business::MODULES, $data['modules']))]);
        Entitlements::forget($business);

        return response()->json(['data' => ['id' => $business->id, 'modules' => $business->modules]]);
    }

    private function fresh(Business $business): Business
    {
        return $business->refresh()
            ->load(['plan:id,code,name', 'subscriptionEntries' => fn ($q) => $q->notVoided()])
            ->loadCount('users');
    }

    /** Expects plan and non-voided subscriptionEntries loaded and users_count counted. */
    private function summary(Business $b): array
    {
        return [
            'id' => $b->id,
            'name' => $b->name,
            'slug' => $b->slug,
            'business_type' => $b->business_type,
            // Shown as "Wholesale & Retail": a retail business with the wholesale_tier module ticked.
            'wholesale' => $b->business_type === 'retail' && in_array('wholesale_tier', $b->modules ?? [], true),
            'industry' => $b->industry,
            'owner_name' => $b->owner_name,
            'phone' => $b->contact_phone,
            'plan' => $b->plan ? ['id' => $b->plan->id, 'code' => $b->plan->code, 'name' => $b->plan->name] : null,
            'is_active' => $b->is_active,
            'users_count' => $b->users_count,
            'access' => AccessStatus::for($b)->toArray(),
            // Project 4: the business logo (settings.logo_path on the public disk), or null.
            'logo_url' => $b->logoUrl(),
        ];
    }
}
