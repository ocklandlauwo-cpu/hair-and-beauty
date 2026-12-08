<?php

namespace App\Services\Sms;

use RuntimeException;

/** A send that was refused before anything was written or sent. */
final class SmsException extends RuntimeException
{
    /** Set only when the send was refused for lack of SMS. */
    public ?int $needed = null;

    public ?int $left = null;

    public static function notEnough(int $needed, int $left): self
    {
        $e = new self("You need {$needed} SMS but have {$left} left.");
        $e->needed = $needed;
        $e->left = $left;

        return $e;
    }

    public static function disabled(): self
    {
        return new self('SMS is not available for this business.');
    }

    public function isNotEnough(): bool
    {
        return $this->needed !== null;
    }
}
