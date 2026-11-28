<?php

namespace App\Services\Registration;

use App\Enums\AuditEvent;
use App\Enums\IdentificationType;
use App\Models\Patient;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Sha\ShaConsent;
use App\Services\Sha\ShaGateway;
use App\Services\Sha\ShaMember;
use Illuminate\Support\Facades\Cache;

/**
 * SHA lookup for registration: checks our own records first, audits every lookup
 * (masked IDs only) and keeps verified members for 30 minutes until registration.
 */
class ShaVerification
{
    public const VERIFIED_TTL_MINUTES = 30;

    public function __construct(private ShaGateway $gateway, private AuditLogger $audit) {}

    public function existingPatientWith(IdentificationType $type, string $number, ?Patient $except = null): ?Patient
    {
        return Patient::query()
            ->whereNull('merged_into_id')
            ->where('identification_type', $type)
            ->where('identification_number', strtoupper(trim($number)))
            ->when($except, fn ($query) => $query->whereKeyNot($except->id))
            ->first();
    }

    public function requestConsent(IdentificationType $type, string $number, User $actor): ShaConsent
    {
        $this->audit->log(AuditEvent::ShaLookup, null, null, ['identification_type' => $type->value, 'identification' => $this->mask($number)], ['registration', 'sha'], $actor);

        return $this->gateway->requestConsent($type, strtoupper(trim($number)));
    }

    public function verify(string $requestId, string $otp, User $actor): ShaMember
    {
        $member = $this->gateway->verify($requestId, $otp);

        Cache::put($this->key($requestId), $member->toArray(), now()->addMinutes(self::VERIFIED_TTL_MINUTES));

        $this->audit->log(AuditEvent::ShaVerified, null, null, [
            'identification_type' => $member->identificationType,
            'identification' => $this->mask($member->identificationNumber),
            'membership' => $member->membershipStatus,
        ], ['registration', 'sha'], $actor);

        return $member;
    }

    public function verifiedMember(string $requestId): ?ShaMember
    {
        $data = Cache::get($this->key($requestId));

        return $data ? ShaMember::fromArray($data) : null;
    }

    public function forget(string $requestId): void
    {
        Cache::forget($this->key($requestId));
    }

    private function mask(string $number): string
    {
        return str_repeat('•', max(0, strlen($number) - 4)).substr($number, -4);
    }

    private function key(string $requestId): string
    {
        return 'sha:verified:'.$requestId;
    }
}
