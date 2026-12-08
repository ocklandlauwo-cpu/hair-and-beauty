<?php

namespace App\Support;

final class Money
{
    /** Unit price x quantity, rounded half-up to 2 decimals. Positive values only; bcmath, no floats. */
    public static function lineTotal(string $unitPrice, string $quantity): string
    {
        return bcadd(bcmul($unitPrice, $quantity, 5), '0.005', 2);
    }
}
