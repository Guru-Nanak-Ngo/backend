<?php

namespace App\Enums;

/**
 * Standard dosing frequencies; doses per day drive the suggested quantity.
 */
enum DosingFrequency: string
{
    case Od = 'od';
    case Bd = 'bd';
    case Tds = 'tds';
    case Qid = 'qid';
    case Nocte = 'nocte';
    case Stat = 'stat';
    case Weekly = 'weekly';
    case Prn = 'prn';

    public function label(): string
    {
        return match ($this) {
            self::Od => 'Once daily',
            self::Bd => 'Twice daily',
            self::Tds => 'Three times daily',
            self::Qid => 'Four times daily',
            self::Nocte => 'At night',
            self::Stat => 'Single dose now',
            self::Weekly => 'Once weekly',
            self::Prn => 'When required',
        };
    }

    /**
     * Total doses over the course, or null when it cannot be worked out (PRN, missing duration).
     */
    public function totalDoses(?int $durationDays): ?float
    {
        return match ($this) {
            self::Stat => 1,
            self::Prn => null,
            self::Weekly => $durationDays ? (float) max(1, (int) ceil($durationDays / 7)) : null,
            default => $durationDays ? (float) ($durationDays * match ($this) {
                self::Bd => 2, self::Tds => 3, self::Qid => 4, default => 1,
            }) : null,
        };
    }

    /**
     * Parse common prescription shorthand and words ("BD", "twice a day", "1x3", "8 hourly").
     */
    public static function parse(?string $value): ?self
    {
        $text = strtolower(trim((string) $value));

        if ($text === '') {
            return null;
        }

        return self::tryFrom(str_replace(['.', ' '], '', $text)) ?? match (true) {
            (bool) preg_match('/\b(weekly|once a week)\b/', $text) => self::Weekly,
            (bool) preg_match('/\b(once|1 ?x ?1|24 ?hourly|daily)\b/', $text) && ! str_contains($text, 'twice') => self::Od,
            (bool) preg_match('/\b(twice|1 ?x ?2|2 ?x ?1|12 ?hourly|bid)\b/', $text) => self::Bd,
            (bool) preg_match('/\b(three times|thrice|1 ?x ?3|3 ?x ?1|8 ?hourly|tid)\b/', $text) => self::Tds,
            (bool) preg_match('/\b(four times|1 ?x ?4|6 ?hourly)\b/', $text) => self::Qid,
            (bool) preg_match('/\b(night|bedtime|hs)\b/', $text) => self::Nocte,
            (bool) preg_match('/\b(as needed|when required|if needed|prn)\b/', $text) => self::Prn,
            (bool) preg_match('/\b(stat|single dose|now)\b/', $text) => self::Stat,
            default => null,
        };
    }
}
