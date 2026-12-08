<?php

namespace App\Services\Sms;

use RuntimeException;

/** A send that was refused before anything was written or sent. */
final class SmsException extends RuntimeException
{
    public static function notEnough(int $needed, int $left): self
    {
        return new self("You need {$needed} SMS but have {$left} left.");
    }

    public static function disabled(): self
    {
        return new self('SMS is not available for this business.');
    }
}
