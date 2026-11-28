<?php

namespace App\Services\Sha;

use App\Enums\IdentificationType;
use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Offline stand-in for the SHA API. Deterministic: the same ID always returns the same member.
 *
 * Test IDs:
 *   ends in 0      → not registered on SHA
 *   ends in 9      → member found, coverage inactive
 *   00000000       → SHA unavailable
 *   anything else  → active SHIF member
 * OTP: config('services.sha.mock_otp') (123456).
 */
class MockShaGateway implements ShaGateway
{
    public const CONSENT_TTL_MINUTES = 5;

    public const MAX_ATTEMPTS = 3;

    private const FIRST_NAMES = [
        'male' => ['Brian', 'Kevin', 'Dennis', 'Peter', 'Juma', 'Otieno', 'Kamau', 'Mwangi', 'Hassan', 'Kipchoge', 'Baraka', 'Collins'],
        'female' => ['Wanjiku', 'Akinyi', 'Achieng', 'Faith', 'Mercy', 'Grace', 'Amina', 'Zawadi', 'Nekesa', 'Chebet', 'Wairimu', 'Esther'],
    ];

    private const LAST_NAMES = ['Kamau', 'Otieno', 'Mwangi', 'Wanjiru', 'Odhiambo', 'Njoroge', 'Kiptoo', 'Mutua', 'Onyango', 'Wafula', 'Cheruiyot', 'Ochieng', 'Muthoni', 'Kariuki'];

    private const COUNTIES = [
        'Nairobi' => ['Westlands', 'Kasarani', 'Embakasi East', 'Langata'],
        'Kiambu' => ['Thika Town', 'Ruiru', 'Kikuyu', 'Limuru'],
        'Nakuru' => ['Nakuru Town East', 'Naivasha', 'Gilgil'],
        'Mombasa' => ['Nyali', 'Kisauni', 'Likoni'],
        'Kisumu' => ['Kisumu Central', 'Kisumu East', 'Seme'],
        'Machakos' => ['Machakos Town', 'Mavoko', 'Kangundo'],
    ];

    public function requestConsent(IdentificationType $type, string $number): ShaConsent
    {
        $number = strtoupper(trim($number));

        if ($number === '00000000') {
            throw ShaException::unavailable();
        }

        if (str_ends_with($number, '0')) {
            throw ShaException::notFound($type->label());
        }

        $member = $this->member($type, $number);
        $requestId = (string) Str::ulid();
        $expiresAt = CarbonImmutable::now()->addMinutes(self::CONSENT_TTL_MINUTES);

        Cache::put($this->key($requestId), ['member' => $member->toArray(), 'attempts' => 0], $expiresAt);

        return new ShaConsent($requestId, (string) PhoneNumber::mask($member->phone), $expiresAt);
    }

    public function verify(string $requestId, string $otp): ShaMember
    {
        $pending = Cache::get($this->key($requestId));

        if ($pending === null) {
            throw ShaException::expired();
        }

        if (! hash_equals((string) config('services.sha.mock_otp', '123456'), trim($otp))) {
            $attempts = $pending['attempts'] + 1;
            $left = self::MAX_ATTEMPTS - $attempts;

            $left > 0
                ? Cache::put($this->key($requestId), [...$pending, 'attempts' => $attempts], now()->addMinutes(self::CONSENT_TTL_MINUTES))
                : Cache::forget($this->key($requestId));

            throw ShaException::wrongCode($left);
        }

        Cache::forget($this->key($requestId));

        return ShaMember::fromArray($pending['member']);
    }

    /**
     * The (fake) member behind an ID. Same input → same output.
     */
    public function member(IdentificationType $type, string $number): ShaMember
    {
        $random = new Randomizer(new Mt19937(crc32($type->value.'|'.$number)));
        $pick = fn (array $items) => $items[$random->getInt(0, count($items) - 1)];

        $gender = $random->getInt(0, 1) === 0 ? 'male' : 'female';
        $isChild = $type === IdentificationType::BirthCertificate;
        $age = $isChild ? $random->getInt(0, 17) : $random->getInt(18, 80);
        $county = $pick(array_keys(self::COUNTIES));
        $dateOfBirth = CarbonImmutable::create(CarbonImmutable::now()->year - $age, $random->getInt(1, 12), $random->getInt(1, 28));

        return new ShaMember(
            crNumber: 'CR'.str_pad((string) (crc32('cr|'.$number) % 10_000_000_000), 10, '0', STR_PAD_LEFT),
            firstName: $pick(self::FIRST_NAMES[$gender]),
            middleName: $random->getInt(0, 2) === 0 ? null : $pick(self::FIRST_NAMES[$gender]),
            lastName: $pick(self::LAST_NAMES),
            gender: $gender,
            dateOfBirth: $dateOfBirth->toDateString(),
            phone: '2547'.str_pad((string) $random->getInt(0, 99_999_999), 8, '0', STR_PAD_LEFT),
            identificationType: $type->value,
            identificationNumber: $number,
            county: $county,
            subCounty: $pick(self::COUNTIES[$county]),
            membershipStatus: str_ends_with($number, '9') ? 'inactive' : 'active',
            scheme: 'SHIF',
            memberType: $isChild ? 'beneficiary' : 'principal',
            registeredOn: CarbonImmutable::create(2024, 10, 1)->addDays($random->getInt(0, 600))->toDateString(),
        );
    }

    private function key(string $requestId): string
    {
        return 'sha:consent:'.$requestId;
    }
}
