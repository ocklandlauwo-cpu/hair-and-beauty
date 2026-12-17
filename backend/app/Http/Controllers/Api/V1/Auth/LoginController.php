<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Api\V1\PublicBusinessController;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\TwoFactor;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class LoginController extends Controller
{
    /** A bcrypt hash checked when no user matches, so a miss costs the same time as a wrong password. */
    private const DUMMY_HASH = '$2y$12$jxAjJSaUhKLsjfNdWPF7jO4AjZCtEB74OAfQgG1NfHpcruEK0/lye';

    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'login' => ['required', 'string'],
            'password' => ['required', 'string'],
            // Branded login (/biashara-kidigit/{slug}): only that business's staff may sign in.
            'business_slug' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $login = trim($validated['login']);
        $slug = $validated['business_slug'] ?? null;
        $branded = $slug !== null && $slug !== '';
        // Resolved before the user lookup so the work done does not depend on who the user is.
        $brandBusiness = $branded ? PublicBusinessController::activeBySlug($slug) : null;

        // Global lookup: the caller is a guest, and super admins / other businesses
        // must be reachable regardless of the current business context.
        $query = User::withoutGlobalScopes();
        $user = str_contains($login, '@')
            ? $query->whereRaw('lower(email) = ?', [mb_strtolower($login)])->first()
            : $query->where('phone', PhoneNumber::normalize($login))->first();

        if (! $user) {
            Hash::check($validated['password'], self::DUMMY_HASH);
        }

        // On a branded login, a user who is not that (open) business's staff, or a super admin,
        // gets exactly the wrong-credentials answer, after the same password check.
        $passwordOk = $user && Hash::check($validated['password'], $user->password);
        $outsider = $branded && (
            ! $user
            || $brandBusiness === null
            || $user->isSuperAdmin()
            || $user->business_id === null
            || (int) $user->business_id !== (int) $brandBusiness->id
        );

        if (! $passwordOk || $outsider) {
            throw ValidationException::withMessages([
                'login' => ['The provided credentials are incorrect.'],
            ]);
        }

        self::assertCanSignIn($user);

        // Two-step login: no token yet; the app asks for a code (POST /auth/two-factor/challenge).
        if (TwoFactor::enabled($user)) {
            return response()->json(['data' => [
                'two_factor_required' => true,
                'challenge' => TwoFactor::startChallenge($user),
            ]]);
        }

        return response()->json(['data' => self::issue($user)]);
    }

    /** An inactive user or business cannot sign in (checked again at the two-step answer). */
    public static function assertCanSignIn(User $user): void
    {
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
    }

    /** @return array{token: string, user: array} */
    public static function issue(User $user): array
    {
        return [
            'token' => $user->createToken('api')->plainTextToken,
            'user' => MeController::payload($user),
        ];
    }
}
