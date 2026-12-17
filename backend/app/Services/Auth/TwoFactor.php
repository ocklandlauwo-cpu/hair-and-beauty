<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Support\Totp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Two-step login for admins and super admins: an authenticator-app code (TOTP) or a one-time
 * recovery code after the password. Opt-in per user.
 */
class TwoFactor
{
    public const ISSUER = 'Biashara Kidigit';

    public const RECOVERY_CODES = 10;

    /** Minutes a login challenge stays valid, and the wrong answers it allows. */
    public const CHALLENGE_MINUTES = 5;

    public const CHALLENGE_ATTEMPTS = 5;

    /** Wrong answers one account may give across all its challenges within ACCOUNT_WINDOW_MINUTES. */
    public const ACCOUNT_FAILURES = 10;

    public const ACCOUNT_WINDOW_MINUTES = 15;

    public static function allowed(User $user): bool
    {
        return in_array($user->role, ['admin', 'super_admin'], true);
    }

    public static function enabled(User $user): bool
    {
        return $user->two_factor_confirmed_at !== null && $user->two_factor_secret !== null;
    }

    /** Stores a new secret (not active until confirmed) and returns it with its otpauth link. */
    public static function setup(User $user): array
    {
        $secret = Totp::newSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null, 'two_factor_last_step' => null])->save();

        return ['secret' => $secret, 'otpauth_uri' => Totp::uri($secret, self::ISSUER, $user->email ?? (string) $user->phone)];
    }

    /** Turns it on when $code matches the pending secret; returns the recovery codes, or null. */
    public static function confirm(User $user, string $code): ?array
    {
        return DB::transaction(function () use ($user, $code) {
            $locked = User::withoutGlobalScopes()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($locked->two_factor_secret === null || self::enabled($locked)) {
                return null;
            }
            $step = Totp::verify($locked->two_factor_secret, $code, Totp::step(), null);
            if ($step === null) {
                return null;
            }
            [$plain, $hashes] = self::newRecoveryCodes();
            $locked->forceFill(['two_factor_confirmed_at' => now(), 'two_factor_last_step' => $step, 'two_factor_recovery_codes' => $hashes])->save();

            return $plain;
        });
    }

    public static function regenerateRecoveryCodes(User $user): array
    {
        [$plain, $hashes] = self::newRecoveryCodes();
        $user->forceFill(['two_factor_recovery_codes' => $hashes])->save();

        return $plain;
    }

    public static function disable(User $user): void
    {
        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null])->save();
    }

    public static function recoveryCodesLeft(User $user): int
    {
        return count($user->two_factor_recovery_codes ?? []);
    }

    /**
     * Checks a sign-in answer: an app code (each step once, never older than the last used) or a
     * recovery code (used up). Locks the user row so two answers cannot both use the same code.
     */
    public static function verifyAnswer(User $user, ?string $code, ?string $recoveryCode): bool
    {
        return DB::transaction(function () use ($user, $code, $recoveryCode) {
            $locked = User::withoutGlobalScopes()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (! self::enabled($locked)) {
                return false;
            }
            if ($code !== null && $code !== '') {
                $step = Totp::verify($locked->two_factor_secret, $code, Totp::step(), $locked->two_factor_last_step);
                if ($step === null) {
                    return false;
                }
                $locked->forceFill(['two_factor_last_step' => $step])->save();

                return true;
            }
            if ($recoveryCode !== null && $recoveryCode !== '') {
                $hash = self::hashRecovery($recoveryCode);
                $left = $locked->two_factor_recovery_codes ?? [];
                $i = array_search($hash, $left, true);
                if ($i === false) {
                    return false;
                }
                array_splice($left, $i, 1);
                $locked->forceFill(['two_factor_recovery_codes' => array_values($left)])->save();

                return true;
            }

            return false;
        });
    }

    /** A login challenge for $user: a random token kept for CHALLENGE_MINUTES. */
    public static function startChallenge(User $user): string
    {
        $token = Str::random(64);
        Cache::put(self::challengeKey($token), ['user_id' => $user->id], now()->addMinutes(self::CHALLENGE_MINUTES));

        return $token;
    }

    /** The user of a live challenge, or null. */
    public static function challengeUser(string $token): ?User
    {
        $c = Cache::get(self::challengeKey($token));

        return $c === null ? null : User::withoutGlobalScopes()->find($c['user_id']);
    }

    /**
     * Counts an answer BEFORE it is checked, with atomic counters, so answers sent at the same time
     * cannot get past the limits. 'ok' to check it; 'challenge' when this challenge has had its
     * CHALLENGE_ATTEMPTS; 'account' when the account is over ACCOUNT_FAILURES in the window.
     */
    public static function countAttempt(string $token, User $user): string
    {
        $attempts = self::bump('two-factor-attempts:'.hash('sha256', $token), self::CHALLENGE_MINUTES);
        if ($attempts > self::CHALLENGE_ATTEMPTS) {
            Cache::forget(self::challengeKey($token));

            return 'challenge';
        }
        // Counted as a failure up front; a right answer clears it (succeeded()).
        if (self::bump(self::accountKey($user), self::ACCOUNT_WINDOW_MINUTES) > self::ACCOUNT_FAILURES) {
            return 'account';
        }

        return 'ok';
    }

    /** A right answer: the challenge is spent and the account's failure count starts again. */
    public static function succeeded(string $token, User $user): void
    {
        Cache::forget(self::challengeKey($token));
        Cache::forget(self::accountKey($user));
    }

    /** Atomic counter that expires $minutes after its first use (never extended). */
    private static function bump(string $key, int $minutes): int
    {
        Cache::add($key, 0, now()->addMinutes($minutes));

        return (int) Cache::increment($key);
    }

    private static function accountKey(User $user): string
    {
        return 'two-factor-failures:user:'.$user->id;
    }

    private static function challengeKey(string $token): string
    {
        return 'two-factor-challenge:'.hash('sha256', $token);
    }

    /** @return array{0: list<string>, 1: list<string>} the codes to show (XXXXX-XXXXX) and their hashes */
    private static function newRecoveryCodes(): array
    {
        $plain = [];
        while (count($plain) < self::RECOVERY_CODES) {
            $raw = '';
            for ($i = 0; $i < 10; $i++) {
                $raw .= 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'[random_int(0, 31)];
            }
            $plain[substr($raw, 0, 5).'-'.substr($raw, 5)] = true;
        }
        $plain = array_keys($plain);

        return [$plain, array_map(self::hashRecovery(...), $plain)];
    }

    private static function hashRecovery(string $code): string
    {
        return hash('sha256', strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code)));
    }
}
