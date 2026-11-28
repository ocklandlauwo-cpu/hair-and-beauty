<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Api\V1\Platform\ImpersonationController;
use App\Http\Controllers\Controller;
use App\Models\ImpersonationLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/** Ends a "Log in as" session: revokes the impersonation token and closes its audit log row. */
class EndImpersonationController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user->currentAccessToken();

        if (! $token instanceof PersonalAccessToken || $token->name !== ImpersonationController::TOKEN_NAME) {
            throw ValidationException::withMessages([
                'token' => 'This session is not an impersonation session.',
            ]);
        }

        DB::transaction(function () use ($token, $user) {
            ImpersonationLog::where('token_id', $token->id)
                ->where('user_id', $user->id)
                ->whereNull('ended_at')
                ->update(['ended_at' => now()]);

            $token->delete();
        });

        return response()->json(['message' => 'Impersonation ended']);
    }
}
