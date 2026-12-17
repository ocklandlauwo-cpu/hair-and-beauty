<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Services\Auth\TwoFactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/** Two-step login: the signed-in user's own settings, and the second step of signing in. */
class TwoFactorController extends Controller
{
    public function status(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json(['data' => [
            'allowed' => TwoFactor::allowed($user),
            'enabled' => TwoFactor::enabled($user),
            'recovery_codes_left' => TwoFactor::enabled($user) ? TwoFactor::recoveryCodesLeft($user) : 0,
        ]]);
    }

    public function setup(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(TwoFactor::allowed($user), 403, 'Two-step login is for admins.');
        $this->checkPassword($request);
        if (TwoFactor::enabled($user)) {
            throw ValidationException::withMessages(['password' => 'Two-step login is already on. Turn it off first to set up a new phone.']);
        }

        return response()->json(['data' => TwoFactor::setup($user)]);
    }

    public function confirm(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(TwoFactor::allowed($user), 403, 'Two-step login is for admins.');
        $code = (string) $request->validate(['code' => ['required', 'string', 'max:20']])['code'];
        $codes = TwoFactor::confirm($user, $code);
        if ($codes === null) {
            throw ValidationException::withMessages(['code' => 'That code is not right. Check the time on your phone and try the newest code.']);
        }

        return response()->json(['data' => ['recovery_codes' => $codes]]);
    }

    public function recoveryCodes(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->checkPassword($request);
        if (! TwoFactor::enabled($user)) {
            throw ValidationException::withMessages(['password' => 'Two-step login is off.']);
        }

        return response()->json(['data' => ['recovery_codes' => TwoFactor::regenerateRecoveryCodes($user)]]);
    }

    public function disable(Request $request): JsonResponse
    {
        $this->checkPassword($request);
        TwoFactor::disable($request->user());

        return response()->json(['data' => ['enabled' => false]]);
    }

    /** Second step of signing in: a challenge from POST /auth/login and an app code or a recovery code. */
    public function challenge(Request $request): JsonResponse
    {
        $v = $request->validate([
            'challenge' => ['required', 'string', 'max:100'],
            'code' => ['nullable', 'string', 'max:20', 'required_without:recovery_code'],
            'recovery_code' => ['nullable', 'string', 'max:30'],
        ]);
        $wrong = fn () => ValidationException::withMessages(['code' => 'That code is not right, or the sign-in took too long. Try again.']);

        $user = TwoFactor::challengeUser($v['challenge']);
        if ($user === null) {
            throw $wrong();
        }
        // Counted before checking, so parallel answers cannot get past the limits.
        $count = TwoFactor::countAttempt($v['challenge'], $user);
        if ($count === 'account') {
            throw ValidationException::withMessages(['code' => 'Too many wrong codes for this account. Wait '.TwoFactor::ACCOUNT_WINDOW_MINUTES.' minutes, then sign in again.']);
        }
        if ($count !== 'ok' || ! TwoFactor::verifyAnswer($user, $v['code'] ?? null, $v['recovery_code'] ?? null)) {
            throw $wrong();
        }
        TwoFactor::succeeded($v['challenge'], $user);
        LoginController::assertCanSignIn($user);

        return response()->json(['data' => LoginController::issue($user)]);
    }

    private function checkPassword(Request $request): void
    {
        $password = (string) $request->validate(['password' => ['required', 'string']])['password'];
        if (! Hash::check($password, $request->user()->password)) {
            throw ValidationException::withMessages(['password' => 'The password is not right.']);
        }
    }
}
