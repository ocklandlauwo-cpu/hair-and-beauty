<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Api\V1\Platform\Concerns\RefusesVehicleBusiness;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Location;
use App\Support\BusinessContext;
use App\Support\Subscription\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A business's stores and shops, managed by the Super Admin. locations is RLS-protected,
 * so every read and write runs inside the business's context; a location of another
 * business is simply not found (404).
 */
class BusinessLocationController extends Controller
{
    use RefusesVehicleBusiness;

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
        if ($business->isSingleShop()) {
            throw ValidationException::withMessages(['type' => 'This business works with one shop only: no store or second shop can be added.']);
        }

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
            $row = Location::where('business_id', $business->id)->lockForUpdate()->findOrFail($location);
            $wasActive = $row->is_active;
            // A retail business needs an active store (purchases arrive there): never switch off the last one.
            if ($row->type === 'store' && $wasActive && array_key_exists('is_active', $data) && ! $data['is_active']
                && ! Location::where('business_id', $business->id)->where('type', 'store')->where('is_active', true)->whereKeyNot($row->id)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['is_active' => 'This is the business\'s only active store. Add or switch on another store first.']);
            }
            $row->update($data);
            $reactivated = ! $wasActive && $row->is_active;

            return $row->fresh();
        });

        return response()->json($this->withWarning(
            ['data' => $row->only(self::FIELDS)], $business, $reactivated && $row->type === 'shop',
        ));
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
