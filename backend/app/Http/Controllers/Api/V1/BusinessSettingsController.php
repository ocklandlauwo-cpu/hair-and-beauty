<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Support\BusinessContext;
use App\Support\Subscription\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** A business admin's settings (businesses.settings). Other settings keys are kept. */
class BusinessSettingsController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        if (! $request->user()->hasPermission('settings.manage')) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $validated = $request->validate([
            'direct_purchase_roles' => ['required', 'array', 'min:1', function (string $attribute, mixed $value, \Closure $fail) {
                if (is_array($value) && ! in_array('admin', $value, true)) {
                    $fail('The admin role must always be allowed to receive purchases into a shop.');
                }
            }],
            'direct_purchase_roles.*' => ['required', 'string', 'distinct', Rule::in(Entitlements::DIRECT_PURCHASE_ROLES)],
        ]);

        $roles = array_values(array_intersect(Entitlements::DIRECT_PURCHASE_ROLES, $validated['direct_purchase_roles']));

        // Platform table without RLS: always the caller's own business. One statement, so a
        // concurrent write of another settings key is not lost.
        $businessId = BusinessContext::id();
        DB::update(
            "UPDATE businesses SET settings = settings || jsonb_build_object('direct_purchase_roles', ?::jsonb), updated_at = now() WHERE id = ?",
            [json_encode($roles), $businessId],
        );

        $business = Business::findOrFail($businessId);
        Entitlements::forget($business);

        return response()->json(['data' => [
            'settings' => $business->settings,
            'entitlements' => Entitlements::for($business)->toArray(),
        ]]);
    }
}
