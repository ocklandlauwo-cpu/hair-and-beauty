<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Platform\StoreBusinessRequest;
use App\Http\Requests\Api\V1\Platform\UpdateBusinessRequest;
use App\Models\Business;
use App\Models\Location;
use App\Models\SubscriptionEntry;
use App\Models\User;
use App\Services\Platform\CreateBusiness;
use App\Support\BusinessContext;
use App\Support\Subscription\AccessStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BusinessController extends Controller
{
    private const STATUSES = [
        AccessStatus::INACTIVE, AccessStatus::TRIAL, AccessStatus::ACTIVE, AccessStatus::GRACE, AccessStatus::READ_ONLY,
    ];

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'expiring_within' => ['nullable', 'integer', 'min:0', 'max:3650'],
        ]);

        $rows = Business::query()
            ->with(['plan:id,code,name', 'subscriptionEntries' => fn ($q) => $q->notVoided()])
            ->withCount('users')
            ->orderBy('name')
            ->get()
            ->map(fn (Business $b) => $this->summary($b))
            ->when($filters['status'] ?? null, fn ($c, $status) => $c->where('access.status', $status))
            ->when(isset($filters['expiring_within']), fn ($c) => $c->filter(fn (array $row) => in_array($row['access']['status'], [AccessStatus::TRIAL, AccessStatus::ACTIVE], true)
                && $row['access']['days_left'] !== null
                && $row['access']['days_left'] >= 0
                && $row['access']['days_left'] <= (int) $filters['expiring_within']))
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
            ->get(['id', 'name', 'email', 'phone', 'role', 'is_active'])
            ->map->only(['id', 'name', 'email', 'phone', 'role', 'is_active']);

        // locations is RLS-protected: read it inside the business's context.
        $locations = BusinessContext::run($business, fn () => Location::orderBy('type')->orderBy('name')
            ->get(['id', 'name', 'type', 'is_active'])
            ->map->only(['id', 'name', 'type', 'is_active']));

        $entries = SubscriptionEntry::where('business_id', $business->id)
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get()
            ->map(fn (SubscriptionEntry $e) => $this->entry($e));

        return response()->json(['data' => $this->summary($business) + [
            'email' => $business->contact_email,
            'address' => $business->address,
            'tin' => $business->tin,
            'trial_ends_at' => $business->trial_ends_at?->toDateString(),
            'users' => $users,
            'locations' => $locations,
            'entries' => $entries,
        ]]);
    }

    public function store(StoreBusinessRequest $request, CreateBusiness $create): JsonResponse
    {
        $business = $create->handle($request->validated(), $request->user());

        return response()->json(['data' => ['id' => $business->id]], 201);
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
            'industry' => $b->industry,
            'owner_name' => $b->owner_name,
            'phone' => $b->contact_phone,
            'plan' => $b->plan ? ['id' => $b->plan->id, 'code' => $b->plan->code, 'name' => $b->plan->name] : null,
            'is_active' => $b->is_active,
            'users_count' => $b->users_count,
            'access' => AccessStatus::for($b)->toArray(),
        ];
    }

    private function entry(SubscriptionEntry $e): array
    {
        return [
            'id' => $e->id,
            'type' => $e->type,
            'plan_id' => $e->plan_id,
            'billing_cycle' => $e->billing_cycle,
            'addon_type' => $e->addon_type,
            'addon_quantity' => $e->addon_quantity,
            'period_start' => $e->period_start?->toDateString(),
            'period_end' => $e->period_end?->toDateString(),
            'amount' => $e->amount,
            'payment_method' => $e->payment_method,
            'payment_reference' => $e->payment_reference,
            'paid_at' => $e->paid_at?->toDateString(),
            'note' => $e->note,
            'created_by' => $e->created_by,
            'created_at' => $e->created_at?->toIso8601String(),
            'voided_at' => $e->voided_at?->toIso8601String(),
            'voided_by' => $e->voided_by,
            'void_reason' => $e->void_reason,
        ];
    }
}
