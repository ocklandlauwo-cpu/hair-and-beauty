<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Platform\EndImpersonation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Ends a "Log in as" session: revokes the impersonation token and closes its audit log row. */
class EndImpersonationController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user->currentAccessToken();

        if (! EndImpersonation::isImpersonation($token)) {
            throw ValidationException::withMessages([
                'token' => 'This session is not an impersonation session.',
            ]);
        }

        EndImpersonation::end($token);

        return response()->json(['message' => 'Impersonation ended']);
    }
}
