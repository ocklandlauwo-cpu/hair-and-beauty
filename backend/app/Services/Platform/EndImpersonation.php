<?php

namespace App\Services\Platform;

use App\Http\Controllers\Api\V1\Platform\ImpersonationController;
use App\Models\ImpersonationLog;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/** Shared by impersonation end and logout: revokes an impersonation token and closes its audit log row. */
class EndImpersonation
{
    public static function isImpersonation(mixed $token): bool
    {
        return $token instanceof PersonalAccessToken && $token->name === ImpersonationController::TOKEN_NAME;
    }

    public static function end(PersonalAccessToken $token): void
    {
        DB::transaction(function () use ($token) {
            ImpersonationLog::where('token_id', $token->id)
                ->where('user_id', $token->tokenable_id)
                ->whereNull('ended_at')
                ->update(['ended_at' => now()]);

            $token->delete();
        });
    }
}
