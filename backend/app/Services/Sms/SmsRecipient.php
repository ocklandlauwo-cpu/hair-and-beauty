<?php

namespace App\Services\Sms;

/** One person to send an SMS to: a raw phone as entered, plus who they are (for the message row and listings). */
final class SmsRecipient
{
    public function __construct(
        public readonly ?string $rawPhone,
        public readonly ?int $userId = null,
        public readonly ?int $clientId = null,
        public readonly string $label = '',
    ) {}
}
