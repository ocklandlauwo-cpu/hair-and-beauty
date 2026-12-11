<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Location;
use App\Support\BusinessContext;
use App\Support\Subscription\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A business's stores and shops, managed by the Super Admin. locations is RLS-protected,
 * so every read and write runs inside the business's context; a location of another
 * business is simply not found (404).
 */
class BusinessLocationController extends Controller
{
    private const FIELDS = ['id', 'name', 'type', 'is_active'];

    public function store(Request $request, Business $business): JsonResponse
    {
        if ($business->isVehicle()) {
            return $this->typeMismatch();
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'type' => ['required', Rule::in(['store', 'shop'])],
        ]);

        $location = BusinessContext::run($business, fn () => Location::create($data + ['is_active' => true]));

        return response()->json($this->withWarning(
            ['data' => $location->only(self::FIELDS)], $business, $location->type === 'shop',
        ), 201);
    }

    public function update(Request $request, Business $business, int $location): JsonResponse
    {
        if ($business->isVehicle()) {
            return $this->typeMismatch();
        }

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $reactivated = false;
        $row = BusinessContext::run($business, function () use ($business, $location, $data, &$reactivated) {
            $row = Location::where('business_id', $business->id)->findOrFail($location);
            $wasActive = $row->is_active;
            $row->update($data);
            $reactivated = ! $wasActive && $row->is_active;

            return $row->fresh();
        });

        return response()->json($this->withWarning(
            ['data' => $row->only(self::FIELDS)], $business, $reactivated && $row->type === 'shop',
        ));
    }

    /** A vehicle business has no stores or shops. */
    private function typeMismatch(): JsonResponse
    {
        return response()->json([
            'code' => 'business_type_mismatch',
            'message' => "This feature isn't available for this type of business.",
        ], 422);
    }

    /**
     * The Super Admin is not limited, but when the request added a shop beyond the
     * plan (+ add-ons) the response says so.
     */
    private function withWarning(array $body, Business $business, bool $addedShop): array
    {
        $warning = $addedShop ? Entitlements::for($business)->overLimitWarning('shops') : null;

        return $warning === null ? $body : $body + ['warning' => $warning];
    }
}
