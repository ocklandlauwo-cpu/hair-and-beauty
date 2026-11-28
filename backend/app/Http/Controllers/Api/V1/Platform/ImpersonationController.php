<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Api\V1\Auth\MeController;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\ImpersonationLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Super Admin "Log in as": a short-lived Sanctum token for one of the business's admins, audited. */
class ImpersonationController extends Controller
{
    public const TOKEN_NAME = 'impersonation';

    public const TTL_MINUTES = 120;

    public function store(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate(['user_id' => ['required', 'integer']]);

        if (! $business->is_active) {
            throw ValidationException::withMessages([
                'business' => 'This business account is not active. Reactivate it first.',
            ]);
        }

        // users is app-layer scoped; the platform request has no business context, so look up explicitly.
        $admin = User::withoutGlobalScopes()
            ->whereKey($data['user_id'])
            ->where('business_id', $business->id)
            ->where('role', 'admin')
            ->where('is_active', true)
            ->first();

        if ($admin === null) {
            throw ValidationException::withMessages([
                'user_id' => 'The user must be an active admin of this business.',
            ]);
        }

        // Whole seconds, so the value returned matches what the timestamp column stores.
        $expiresAt = now()->addMinutes(self::TTL_MINUTES)->startOfSecond();

        $newToken = DB::transaction(function () use ($request, $business, $admin, $expiresAt) {
            $newToken = $admin->createToken(self::TOKEN_NAME, ['*'], $expiresAt);

            ImpersonationLog::create([
                'super_admin_id' => $request->user()->id,
                'business_id' => $business->id,
                'user_id' => $admin->id,
                'token_id' => $newToken->accessToken->id,
                'started_at' => now(),
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $newToken;
        });

        return response()->json(['data' => [
            'token' => $newToken->plainTextToken,
            'user' => MeController::payload($admin),
            'business' => ['id' => $business->id, 'name' => $business->name],
            'expires_at' => $expiresAt->toJSON(),
        ]]);
    }
}
