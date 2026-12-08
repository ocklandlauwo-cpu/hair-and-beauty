<?php

namespace App\Support\Sms;

use App\Support\PhoneNumber;

/**
 * The 255XXXXXXXXX form Beem needs, or null when the input is not a Tanzanian number.
 * Wraps PhoneNumber::normalize and also accepts the bare 9-digit form ("758997097"),
 * which PhoneNumber leaves as it is.
 */
final class SmsPhone
{
    public static function normalize(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $phone = PhoneNumber::normalize($raw);

        if (preg_match('/^[1-9]\d{8}$/', $phone)) {
            $phone = '255'.$phone;
        }

        return preg_match('/^255\d{9}$/', $phone) ? $phone : null;
    }
}
