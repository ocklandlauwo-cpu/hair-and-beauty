<?php

use App\Support\PhoneNumber;

test('normalizes Tanzanian phone formats', function (string $raw, string $expected) {
    expect(PhoneNumber::normalize($raw))->toBe($expected);
})->with([
    'local with spaces' => ['0754 405 596', '255754405596'],
    'international with plus' => ['+255754405596', '255754405596'],
    'international digits' => ['255754405596', '255754405596'],
    'local with dashes' => ['0754-405-596', '255754405596'],
    'other formats keep their digits' => ['+1 (555) 123-4567', '15551234567'],
    'short local number unchanged' => ['075440', '075440'],
]);

test('normalizing twice gives the same result', function () {
    $once = PhoneNumber::normalize('0754 405 596');
    expect(PhoneNumber::normalize($once))->toBe($once);
});
