<?php

namespace App\Services\Sha;

use App\Enums\IdentificationType;

/**
 * Social Health Authority member verification.
 *
 * Flow: requestConsent() sends an OTP to the member's registered phone,
 * verify() exchanges the OTP for the member's details and coverage.
 * Implementations: MockShaGateway (default, SHA_DRIVER=mock).
 */
interface ShaGateway
{
    /**
     * @throws ShaException when the member is not found or SHA is unreachable
     */
    public function requestConsent(IdentificationType $type, string $number): ShaConsent;

    /**
     * @throws ShaException when the code is wrong, attempts are exhausted or the request expired
     */
    public function verify(string $requestId, string $otp): ShaMember;
}
