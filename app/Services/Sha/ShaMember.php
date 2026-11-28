<?php

namespace App\Services\Sha;

/**
 * Member details as returned by SHA after consent.
 */
final readonly class ShaMember
{
    public function __construct(
        public string $crNumber,
        public string $firstName,
        public ?string $middleName,
        public string $lastName,
        public string $gender,
        public string $dateOfBirth,
        public string $phone,
        public string $identificationType,
        public string $identificationNumber,
        public string $county,
        public string $subCounty,
        public string $membershipStatus,
        public string $scheme,
        public string $memberType,
        public string $registeredOn,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'cr_number' => $this->crNumber,
            'first_name' => $this->firstName,
            'middle_name' => $this->middleName,
            'last_name' => $this->lastName,
            'gender' => $this->gender,
            'date_of_birth' => $this->dateOfBirth,
            'phone' => $this->phone,
            'identification' => ['type' => $this->identificationType, 'number' => $this->identificationNumber],
            'county' => $this->county,
            'sub_county' => $this->subCounty,
            'membership' => [
                'status' => $this->membershipStatus,
                'scheme' => $this->scheme,
                'member_type' => $this->memberType,
                'registered_on' => $this->registeredOn,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            $data['cr_number'], $data['first_name'], $data['middle_name'], $data['last_name'], $data['gender'],
            $data['date_of_birth'], $data['phone'], $data['identification']['type'], $data['identification']['number'],
            $data['county'], $data['sub_county'], $data['membership']['status'], $data['membership']['scheme'],
            $data['membership']['member_type'], $data['membership']['registered_on'],
        );
    }
}
