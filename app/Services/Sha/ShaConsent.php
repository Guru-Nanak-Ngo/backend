<?php

namespace App\Services\Sha;

use Carbon\CarbonImmutable;

/**
 * A pending consent request: an OTP was sent to the member's phone.
 */
final readonly class ShaConsent
{
    public function __construct(
        public string $requestId,
        public string $maskedPhone,
        public CarbonImmutable $expiresAt,
    ) {}
}
