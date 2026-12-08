<?php

use App\Support\Money;

it('computes line totals rounded half-up to 2 decimals', function (string $price, string $qty, string $expected) {
    expect(Money::lineTotal($price, $qty))->toBe($expected);
})->with([
    'eighth of a kg' => ['3000.00', '0.125', '375.00'],
    'rounds 110.998 up' => ['333.33', '0.333', '111.00'],
    'whole pieces' => ['10.00', '3', '30.00'],
    'exact half rounds up' => ['0.05', '0.1', '0.01'],
    'below half rounds down' => ['0.04', '0.1', '0.00'],
    'integer price' => ['2500', '9.125', '22812.50'],
]);
