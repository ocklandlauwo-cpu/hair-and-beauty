<?php

namespace Tests\Unit;

use App\Support\Sms\SmsSegments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SmsSegmentsTest extends TestCase
{
    public static function cases(): array
    {
        return [
            'empty' => ['', 0],
            '160 gsm' => [str_repeat('a', 160), 1],
            '161 gsm' => [str_repeat('a', 161), 2],
            '306 gsm' => [str_repeat('a', 306), 2],
            '307 gsm' => [str_repeat('a', 307), 3],
            'short with emoji' => ['Habari 😀', 1],
            '70 ucs2 chars' => [str_repeat('a', 68) . '😀', 1],
            '71 units with emoji' => [str_repeat('a', 70) . '😀', 2],
            '134 ucs2 units' => [str_repeat('a', 132) . '😀', 2],
            '135 ucs2 units' => [str_repeat('a', 133) . '😀', 3],
            'extension char counts twice (160 units)' => [str_repeat('a', 158) . '€', 1],
            'extension char counts twice (161 units)' => [str_repeat('a', 159) . '€', 2],
            'extension braces' => [str_repeat('{', 80), 1],
            'extension braces over' => [str_repeat('{', 81), 2],
        ];
    }

    #[DataProvider('cases')]
    public function test_count(string $text, int $expected): void
    {
        $this->assertSame($expected, SmsSegments::count($text));
    }
}
