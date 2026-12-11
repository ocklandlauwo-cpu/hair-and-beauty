<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Support\Subscription\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PlanController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['type' => ['nullable', Rule::in(Plan::TYPES)]]);

        return response()->json(['data' => Plan::query()
            ->when($filters['type'] ?? null, fn ($q, $type) => $q->where('business_type', $type))
            ->orderBy('monthly_price')->orderBy('id')->get()->map(fn (Plan $p) => $this->plan($p))]);
    }

    /** Edits prices, limits, features and the active flag. The code is immutable; past entries keep their amounts. */
    public function update(Request $request, Plan $plan): JsonResponse
    {
        $data = $request->validate([
            'code' => ['sometimes', Rule::in([$plan->code])],
            'business_type' => ['sometimes', Rule::in([$plan->business_type])],
            // Vehicle plans are limited by fleet size; retail plans have no vehicle limit.
            'max_vehicles' => $plan->business_type === 'vehicle'
                ? ['required', 'integer', 'min:1', 'max:100000']
                : ['prohibited'],
            'name' => ['required', 'string', 'max:60'],
            'monthly_price' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'annual_price' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'max_shops' => ['required', 'integer', 'min:0', 'max:100000'],
            'max_users' => ['required', 'integer', 'min:0', 'max:100000'],
            'max_products' => ['nullable', 'integer', 'min:0', 'max:100000000'], // null = unlimited
            'sms_per_month' => ['required', 'integer', 'min:0', 'max:100000000'],
            'features' => ['present', 'array'],
            'features.*' => ['required', 'string', 'distinct', Rule::in(Plan::FEATURES)],
            'is_active' => ['required', 'boolean'],
        ], ['code.in' => 'The plan code cannot be changed.', 'business_type.in' => "The plan's business type can't be changed."]);

        unset($data['code'], $data['business_type']);
        $data['features'] = array_values($data['features']);
        $plan->update($data);
        Entitlements::forget(); // plan features/limits feed every business on it

        return response()->json(['data' => $this->plan($plan->refresh())]);
    }

    private function plan(Plan $p): array
    {
        return [
            'id' => $p->id,
            'code' => $p->code,
            'business_type' => $p->business_type,
            'max_vehicles' => $p->max_vehicles,
            'name' => $p->name,
            'monthly_price' => $p->monthly_price,
            'annual_price' => $p->annual_price,
            'max_shops' => $p->max_shops,
            'max_users' => $p->max_users,
            'max_products' => $p->max_products,
            'sms_per_month' => $p->sms_per_month,
            'features' => $p->features ?? [],
            'is_active' => $p->is_active,
        ];
    }
}
