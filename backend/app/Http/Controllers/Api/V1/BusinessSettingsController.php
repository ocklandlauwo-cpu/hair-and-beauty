<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Services\BusinessLogo;
use App\Support\BusinessContext;
use App\Support\Permissions;
use App\Support\Subscription\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A business admin's settings (businesses.settings) and logo. Other settings keys are kept.
 *
 * PUT takes any of direct_purchase_roles, display_name and default_wholesale_threshold; only the
 * keys sent change (at least one is required).
 */
class BusinessSettingsController extends Controller
{
    private const KEYS = ['direct_purchase_roles', 'display_name', 'default_wholesale_threshold'];

    public function update(Request $request): JsonResponse
    {
        if (! $request->user()->hasPermission('settings.manage')) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        if (! $request->hasAny(self::KEYS)) {
            throw ValidationException::withMessages([
                'settings' => ['Send at least one of: '.implode(', ', self::KEYS).'.'],
            ]);
        }

        $validated = $request->validate([
            'direct_purchase_roles' => ['sometimes', 'required', 'array', 'min:1', function (string $attribute, mixed $value, \Closure $fail) {
                if (is_array($value) && ! in_array('admin', $value, true)) {
                    $fail('The admin role must always be allowed to receive purchases into a shop.');
                }
            }],
            'direct_purchase_roles.*' => ['required', 'string', 'distinct', Rule::in(Entitlements::DIRECT_PURCHASE_ROLES)],
            'display_name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'default_wholesale_threshold' => ['sometimes', 'required', 'integer', 'min:1', 'max:10000'],
        ]);

        $changes = [];
        if (array_key_exists('direct_purchase_roles', $validated)) {
            $changes['direct_purchase_roles'] = array_values(array_intersect(Entitlements::DIRECT_PURCHASE_ROLES, $validated['direct_purchase_roles']));
        }
        if (array_key_exists('display_name', $validated)) {
            $name = trim((string) $validated['display_name']);
            $changes['display_name'] = $name === '' ? null : $name;
        }
        if (array_key_exists('default_wholesale_threshold', $validated)) {
            $changes['default_wholesale_threshold'] = (int) $validated['default_wholesale_threshold'];
        }

        // Platform table without RLS: always the caller's own business. One statement, so a
        // concurrent write of another settings key is not lost.
        $businessId = BusinessContext::id();
        DB::update(
            'UPDATE businesses SET settings = settings || ?::jsonb, updated_at = now() WHERE id = ?',
            [json_encode((object) $changes), $businessId],
        );

        $business = Business::findOrFail($businessId);
        Entitlements::forget($business);

        return response()->json(['data' => [
            'settings' => $business->settings,
            'business' => self::branding($business),
            'entitlements' => Entitlements::for($business)->toArray(),
        ]]);
    }

    /** POST /business/logo (multipart, field `logo`). */
    public function storeLogo(Request $request, BusinessLogo $logos): JsonResponse
    {
        if (! $request->user()->hasPermission('settings.manage')) {
            return Permissions::deniedResponse('settings.manage');
        }

        return self::uploadLogo($request, Business::findOrFail(BusinessContext::id()), $logos);
    }

    /** DELETE /business/logo. */
    public function destroyLogo(Request $request, BusinessLogo $logos): JsonResponse
    {
        if (! $request->user()->hasPermission('settings.manage')) {
            return Permissions::deniedResponse('settings.manage');
        }

        $business = Business::findOrFail(BusinessContext::id());
        $logos->delete($business);

        return response()->json(['data' => self::branding($business)]);
    }

    /** Validates and stores the upload; shared with the Super Admin route. */
    public static function uploadLogo(Request $request, Business $business, BusinessLogo $logos): JsonResponse
    {
        $request->validate(BusinessLogo::rules());

        if ($logos->store($business, $request->file('logo')) === null) {
            return response()->json([
                'code' => 'invalid_logo',
                'message' => 'The logo must be a PNG, JPG, WebP or SVG image, and an SVG may not contain scripts, event handlers or external links.',
            ], 422);
        }

        return response()->json(['data' => self::branding($business)]);
    }

    /** @return array{name: string, display_name: ?string, logo_url: ?string, default_wholesale_threshold: int} */
    public static function branding(Business $business): array
    {
        return [
            'name' => $business->name,
            'display_name' => $business->settings['display_name'] ?? null,
            'logo_url' => $business->logoUrl(),
            'default_wholesale_threshold' => $business->defaultWholesaleThreshold(),
        ];
    }
}
