<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Location;
use App\Support\BusinessContext;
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
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'type' => ['required', Rule::in(['store', 'shop'])],
        ]);

        $location = BusinessContext::run($business, fn () => Location::create($data + ['is_active' => true]));

        return response()->json(['data' => $location->only(self::FIELDS)], 201);
    }

    public function update(Request $request, Business $business, int $location): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $row = BusinessContext::run($business, function () use ($business, $location, $data) {
            $row = Location::where('business_id', $business->id)->findOrFail($location);
            $row->update($data);

            return $row->fresh();
        });

        return response()->json(['data' => $row->only(self::FIELDS)]);
    }
}
