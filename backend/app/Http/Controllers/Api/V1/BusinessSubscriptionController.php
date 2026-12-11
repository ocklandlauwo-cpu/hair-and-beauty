<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\SubscriptionEntry;
use App\Support\BusinessContext;
use App\Support\Subscription\AccessStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A business admin's read-only view of their own subscription. */
class BusinessSubscriptionController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        if (! $request->user()->hasPermission('settings.manage')) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        // Platform tables have no RLS: always filter by the caller's own business.
        $business = Business::with('plan')->findOrFail(BusinessContext::id());
        $plan = $business->plan;

        $entries = SubscriptionEntry::with('plan')
            ->where('business_id', $business->id)
            ->notVoided()
            ->orderByDesc('period_start')->orderByDesc('id')
            ->get()
            ->map(fn (SubscriptionEntry $e) => [
                'type' => $e->type,
                'plan_name' => $e->plan?->name,
                'billing_cycle' => $e->billing_cycle,
                'addon_type' => $e->addon_type,
                'addon_quantity' => $e->addon_quantity,
                'period_start' => $e->period_start?->toDateString(),
                'period_end' => $e->period_end?->toDateString(),
                'amount' => $e->amount,
                'paid_at' => $e->paid_at?->toDateString(),
                'note' => $e->note,
            ])->values();

        return response()->json([
            'plan' => $plan ? $plan->only(['code', 'name', 'business_type', 'max_shops', 'max_vehicles', 'max_users', 'max_products', 'sms_per_month']) : null,
            'access' => AccessStatus::for($business)->toArray(),
            'entries' => $entries,
        ]);
    }
}
