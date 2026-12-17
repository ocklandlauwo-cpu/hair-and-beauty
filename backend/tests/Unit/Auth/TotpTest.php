<?php

use App\Support\Totp;

/* RFC 6238 appendix B, SHA-1 key "12345678901234567890"; 6 digits = the last 6 of the 8-digit values. */

it('matches the RFC 6238 SHA-1 test vectors', function (int $time, string $code) {
    $secret = Totp::base32Encode('12345678901234567890');
    expect(Totp::codeAt($secret, intdiv($time, 30)))->toBe($code);
})->with([
    [59, '287082'],
    [1111111109, '081804'],
    [1111111111, '050471'],
    [1234567890, '005924'],
    [2000000000, '279037'],
    [20000000000, '353130'],
]);

it('round-trips base32 and makes 32-character secrets', function () {
    expect(Totp::base32Decode(Totp::base32Encode('any bytes here')))->toBe('any bytes here');
    $s = Totp::newSecret();
    expect(strlen($s))->toBe(32)->and($s)->toMatch('/^[A-Z2-7]+$/');
});

it('accepts a code one step either side, not two, and never a step already used', function () {
    $secret = Totp::newSecret();
    $now = 1_000_000;

    expect(Totp::verify($secret, Totp::codeAt($secret, $now), $now, null))->toBe($now)
        ->and(Totp::verify($secret, Totp::codeAt($secret, $now - 1), $now, null))->toBe($now - 1)
        ->and(Totp::verify($secret, Totp::codeAt($secret, $now + 1), $now, null))->toBe($now + 1)
        ->and(Totp::verify($secret, Totp::codeAt($secret, $now - 2), $now, null))->toBeNull()
        ->and(Totp::verify($secret, Totp::codeAt($secret, $now), $now, $now))->toBeNull()
        ->and(Totp::verify($secret, Totp::codeAt($secret, $now - 1), $now, $now - 1))->toBeNull()
        ->and(Totp::verify($secret, ' '.Totp::codeAt($secret, $now).' ', $now, null))->toBe($now)
        ->and(Totp::verify($secret, 'abcdef', $now, null))->toBeNull();
});

it('builds an otpauth link', function () {
    expect(Totp::uri('JBSWY3DPEHPK3PXP', 'Biashara Kidigit', 'eli@example.com'))
        ->toBe('otpauth://totp/Biashara%20Kidigit:eli%40example.com?secret=JBSWY3DPEHPK3PXP&issuer=Biashara%20Kidigit&algorithm=SHA1&digits=6&period=30');
});
