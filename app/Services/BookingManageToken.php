<?php

namespace App\Services;

use App\Models\Appointment;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * Short-lived, stateless token that lets a guest manage one booking
 * (sent back as the X-Booking-Token header).
 */
class BookingManageToken
{
    public const TTL_MINUTES = 30;

    public const HEADER = 'X-Booking-Token';

    public function issue(Appointment $appointment): string
    {
        return Crypt::encryptString(json_encode([
            'ref' => $appointment->reference,
            'exp' => now()->addMinutes(self::TTL_MINUTES)->getTimestamp(),
        ]));
    }

    public function expiresAt(): string
    {
        return now()->addMinutes(self::TTL_MINUTES)->toIso8601String();
    }

    public function isValidFor(?string $token, Appointment $appointment): bool
    {
        if (blank($token)) {
            return false;
        }

        try {
            $payload = json_decode(Crypt::decryptString($token), true);
        } catch (DecryptException) {
            return false;
        }

        return is_array($payload)
            && hash_equals($appointment->reference, (string) ($payload['ref'] ?? ''))
            && (int) ($payload['exp'] ?? 0) >= now()->getTimestamp();
    }
}
