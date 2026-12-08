<?php

use App\Rules\Quantity;

function qtyFails(mixed $value, string $measure = 'piece', bool $allowZero = false): bool
{
    $failed = false;
    (new Quantity($measure, $allowZero))->validate('quantity', $value, function () use (&$failed) {
        $failed = true;
    });

    return $failed;
}

it('judges quantities by measure and decimals', function (mixed $value, string $measure, bool $allowZero, bool $fails) {
    expect(qtyFails($value, $measure, $allowZero))->toBe($fails);
})->with([
    'piece 1.5 fails' => ['1.5', 'piece', false, true],
    'piece 1 passes' => ['1', 'piece', false, false],
    'piece 1.000 passes' => ['1.000', 'piece', false, false],
    'piece float 2.0 passes' => [2.0, 'piece', false, false],
    'piece float 1.5 fails' => [1.5, 'piece', false, true],
    'kg 0.125 passes' => ['0.125', 'kg', false, false],
    'kg float 0.125 passes' => [0.125, 'kg', false, false],
    'kg 0.1234 fails' => ['0.1234', 'kg', false, true],
    'zero fails' => ['0', 'kg', false, true],
    'zero passes with allowZero' => ['0', 'kg', true, false],
    'negative fails' => ['-1', 'kg', false, true],
    'negative fails with allowZero' => ['-1', 'kg', true, true],
    'text fails' => ['abc', 'kg', false, true],
    'exponent fails' => ['1e3', 'kg', false, true],
]);

it('names the product in the message', function () {
    $messages = [];
    $measure = fn () => ['measure' => 'piece', 'name' => 'Shampoo'];
    (new Quantity($measure))->validate('items.0.quantity', '1.5', function (string $m) use (&$messages) {
        $messages[] = $m;
    });

    expect($messages)->toBe(['Shampoo: whole numbers only.']);
});
