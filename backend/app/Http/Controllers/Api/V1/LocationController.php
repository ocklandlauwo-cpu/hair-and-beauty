<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Location;
use App\Support\Subscription\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LocationController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => Location::active()->orderBy('type')->orderBy('name')->get()
                ->map->only(['id', 'name', 'type', 'geofence_lat', 'geofence_lng', 'geofence_radius_m', 'is_active']),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $request->user()->hasPermission('settings.manage')) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);
        if (Business::whereKey($request->user()->business_id)->first()?->isSingleShop()) {
            throw ValidationException::withMessages(['type' => 'This business works with one shop only: no second shop can be added.']);
        }

        // Only shops can be added here; the store is created with the business.
        // (update() never changes is_active, so a business admin cannot reactivate a shop.)
        $location = DB::transaction(function () use ($request, $data) {
            Entitlements::forUser($request->user())->lockAndAssertCanAdd('shops');

            return Location::create(['name' => trim($data['name']), 'type' => 'shop'])->refresh();
        });

        return response()->json([
            'data' => $location->only(['id', 'name', 'type', 'geofence_lat', 'geofence_lng', 'geofence_radius_m', 'is_active']),
        ], 201);
    }

    public function update(Request $request, Location $location): JsonResponse
    {
        if (! $request->user()->hasPermission('settings.manage')) {
            return response()->json(['message' => 'Unauthorized.'], 403);
        }

        $data = $request->validate([
            'geofence_lat' => ['required', 'numeric', 'between:-90,90'],
            'geofence_lng' => ['required', 'numeric', 'between:-180,180'],
            'geofence_radius_m' => ['nullable', 'integer', 'min:100', 'max:50000'],
        ]);

        $location->update([
            'geofence_lat' => $data['geofence_lat'],
            'geofence_lng' => $data['geofence_lng'],
            'geofence_radius_m' => $data['geofence_radius_m'] ?? 2000,
        ]);

        return response()->json([
            'data' => $location->only(['id', 'name', 'geofence_lat', 'geofence_lng', 'geofence_radius_m']),
        ]);
    }
}
