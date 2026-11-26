<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class LoginController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'login' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $login = trim($validated['login']);

        // Global lookup: the caller is a guest, and super admins / other businesses
        // must be reachable regardless of the current business context.
        $query = User::withoutGlobalScopes();
        $user = str_contains($login, '@')
            ? $query->whereRaw('lower(email) = ?', [mb_strtolower($login)])->first()
            : $query->where('phone', PhoneNumber::normalize($login))->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'login' => ['The provided credentials are incorrect.'],
            ]);
        }

        if (! $user->is_active) {
            throw ValidationException::withMessages([
                'login' => ['Your account has been deactivated.'],
            ]);
        }

        if ($user->business_id !== null && ! $user->business()->withoutGlobalScopes()->value('is_active')) {
            throw ValidationException::withMessages([
                'login' => ['This business account is not active.'],
            ]);
        }

        $token = $user->createToken('api')->plainTextToken;

        return response()->json([
            'data' => [
                'token' => $token,
                'user' => MeController::payload($user),
            ],
        ]);
    }
}
