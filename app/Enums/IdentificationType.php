<?php

namespace App\Enums;

/**
 * Identity documents accepted at registration (matches SHA identification types).
 */
enum IdentificationType: string
{
    case NationalId = 'national_id';
    case BirthCertificate = 'birth_certificate';
    case AlienId = 'alien_id';
    case RefugeeId = 'refugee_id';
    case Passport = 'passport';

    public function label(): string
    {
        return match ($this) {
            self::NationalId => 'National ID',
            self::BirthCertificate => 'Birth certificate',
            self::AlienId => 'Alien ID',
            self::RefugeeId => 'Refugee ID',
            self::Passport => 'Passport',
        };
    }
}
