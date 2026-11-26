<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Controller;
use App\Models\Business;
use Illuminate\Http\JsonResponse;

class BusinessController extends Controller
{
    public function index(): JsonResponse
    {
        $businesses = Business::query()
            ->withCount('users')
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'industry', 'is_active'])
            ->map(fn (Business $b) => [
                'id' => $b->id,
                'name' => $b->name,
                'slug' => $b->slug,
                'industry' => $b->industry,
                'is_active' => $b->is_active,
                'users_count' => $b->users_count,
            ]);

        return response()->json(['data' => $businesses]);
    }
}
