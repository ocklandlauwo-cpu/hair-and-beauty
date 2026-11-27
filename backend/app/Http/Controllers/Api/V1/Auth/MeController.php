<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Subscription\AccessStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => self::payload($user)]);
    }

    public static function payload(User $user): array
    {
        $business = $user->business_id === null
            ? null
            : $user->business()->withoutGlobalScopes()->first();

        return $user->only([
            'id', 'name', 'email', 'phone', 'role', 'location_id', 'is_active',
        ]) + ['business' => $business ? [
            'id' => $business->id,
            'name' => $business->name,
            'access' => AccessStatus::for($business)->toArray(),
        ] : null];
    }
}
