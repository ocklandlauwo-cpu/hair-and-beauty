<?php

namespace App\Support;

/**
 * Canonical form for Tanzanian phone numbers, so "0754 405 596", "+255754405596",
 * "255754405596" and "0754-405-596" are the same user. Idempotent.
 */
final class PhoneNumber
{
    public static function normalize(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw);

        // Local format: 0XXXXXXXXX (10 digits) -> 255XXXXXXXXX.
        if (strlen($digits) === 10 && $digits[0] === '0') {
            return '255'.substr($digits, 1);
        }

        // 255XXXXXXXXX and anything else: keep the digits as they are.
        return $digits;
    }
}
