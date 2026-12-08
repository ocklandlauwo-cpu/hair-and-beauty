<?php

namespace App\Support\Sms;

class SmsSegments
{
    private const BASIC = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    private const EXTENSION = "^{}\[~]|€\f";

    /** Number of SMS segments the text costs. Empty text is 0. */
    public static function count(string $text): int
    {
        if ($text === '') {
            return 0;
        }

        $gsmLength = 0;
        foreach (mb_str_split($text) as $ch) {
            if (mb_strpos(self::BASIC, $ch) !== false) {
                $gsmLength += 1;
            } elseif (mb_strpos(self::EXTENSION, $ch) !== false) {
                $gsmLength += 2;
            } else {
                $gsmLength = null;
                break;
            }
        }

        if ($gsmLength !== null) {
            return $gsmLength <= 160 ? 1 : (int) ceil($gsmLength / 153);
        }

        // UCS-2: length in UTF-16 code units (an emoji is two units).
        $units = intdiv(strlen(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8')), 2);

        return $units <= 70 ? 1 : (int) ceil($units / 67);
    }
}
