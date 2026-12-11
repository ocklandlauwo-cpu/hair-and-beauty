<?php

namespace App\Support;

/** Plate numbers are stored upper-case with all whitespace removed ("mc 123 abc" -> "MC123ABC"). */
final class PlateNumber
{
    public static function normalize(string $raw): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', '', $raw) ?? '');
    }
}
