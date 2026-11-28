<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Platform\EndImpersonation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LogoutController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user->currentAccessToken();

        // Logging out of an impersonation session also closes its audit log row.
        if (EndImpersonation::isImpersonation($token)) {
            EndImpersonation::end($token);
        } else {
            $token->delete();
        }

        return response()->json(['message' => 'Logged out successfully']);
    }
}
