<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Global login-identity uniqueness. One email or phone = one login across all businesses,
 * so these query the users table directly: the User business scope would hide other
 * businesses' users.
 */
final class UserIdentity
{
    /** Email uniqueness ignores case (login matches lower(email)). */
    public static function emailIsTaken(string $email, ?int $ignoreId = null): bool
    {
        return DB::table('users')
            ->whereRaw('lower(email) = ?', [User::canonicalEmail($email)])
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();
    }

    /** Phones are compared in canonical form. */
    public static function phoneIsTaken(string $phone, ?int $ignoreId = null): bool
    {
        $normalized = PhoneNumber::normalize($phone);

        return $normalized !== '' && DB::table('users')
            ->where('phone', $normalized)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();
    }
}
