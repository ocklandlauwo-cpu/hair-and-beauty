<?php

namespace App\Http\Controllers\Api\V1\Platform;

use App\Http\Controllers\Api\V1\Auth\MeController;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\ImpersonationLog;
use App\Models\Role;
use App\Models\User;
use App\Support\BusinessContext;
use Illuminate\Database\Eloquent\Builder;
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

        [$admins, $builtinOnly] = self::eligibleAdmins($business);
        $admin = $admins->whereKey($data['user_id'])->first();

        if ($admin === null) {
            throw ValidationException::withMessages([
                'user_id' => $builtinOnly
                    ? "The user must be an active user on this business's built-in Administrator role."
                    : 'The user must be an active admin of this business.',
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

    /**
     * Who the Super Admin may log in as: the active users on the business's built-in
     * Administrator role (never restricted), or, only when there are none, any active user on the
     * admin base (a custom admin-based role may lack permissions needed to help the business).
     * users is app-layer scoped and the platform request has no business context, so the query
     * skips the scope; roles is RLS-protected, so it is read in the business's context.
     *
     * @return array{0: Builder<User>, 1: bool} the query, and whether it is limited to the built-in role
     */
    public static function eligibleAdmins(Business $business): array
    {
        $activeAdmins = fn () => User::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('role', 'admin')
            ->where('is_active', true);

        $builtinId = BusinessContext::run($business, fn () => Role::where('is_builtin', true)->where('base_role', 'admin')->value('id'));
        if ($builtinId !== null && $activeAdmins()->where('role_id', $builtinId)->exists()) {
            return [$activeAdmins()->where('role_id', $builtinId), true];
        }

        return [$activeAdmins(), false];
    }
}
