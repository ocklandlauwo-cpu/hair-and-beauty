<?php

namespace App\Services\Sms;

final class BeemResult
{
    /**
     * @param  list<string>  $acceptedIds
     * @param  list<string>  $failedIds
     */
    public function __construct(
        public readonly bool $ok,
        public readonly ?string $requestId = null,
        public readonly array $acceptedIds = [],
        public readonly array $failedIds = [],
        public readonly ?string $error = null,
        public readonly int $validCount = 0,
        public readonly int $invalidCount = 0,
        public readonly ?string $warning = null,
    ) {}
}
