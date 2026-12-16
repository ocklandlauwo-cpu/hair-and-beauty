<?php

namespace App\Support;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Hardening: two requests can both pass the duplicate email / phone check and race to insert; the
 * loser hits the unique index. This answers it like the check would have (422), not with a 500.
 */
final class DuplicateUser
{
    /** @param string $prefix field prefix in the request, e.g. 'admin.' in the business wizard */
    public static function toValidation(UniqueConstraintViolationException $e, string $prefix = ''): ValidationException
    {
        $message = $e->getMessage();
        if (str_contains($message, 'users_phone_unique')) {
            return ValidationException::withMessages([$prefix.'phone' => 'The phone has already been taken.']);
        }
        if (str_contains($message, 'users_email')) {
            return ValidationException::withMessages([$prefix.'email' => 'The email has already been taken.']);
        }

        throw $e;
    }
}
