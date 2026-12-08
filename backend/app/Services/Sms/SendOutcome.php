<?php

namespace App\Services\Sms;

/** The result of one SmsSender::send call. */
final class SendOutcome
{
    /**
     * @param  list<int>  $messageIds  every sms_messages row written, in recipient order (skipped included)
     */
    public function __construct(
        public readonly int $sent,
        public readonly int $failed,
        public readonly int $skipped,
        public readonly int $segmentsCharged,
        public readonly array $messageIds,
    ) {}
}
