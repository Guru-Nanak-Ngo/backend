<?php

namespace App\Support;

/**
 * Kenyan mobile number helpers. Canonical storage format is 2547XXXXXXXX / 2541XXXXXXXX,
 * which is also what M-Pesa STK push expects.
 */
class PhoneNumber
{
    /**
     * Normalise "0712 345 678", "+254712345678", "254712345678", "712345678" → "254712345678".
     * Returns null when the value is not a Kenyan mobile number.
     */
    public static function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $digits = preg_replace('/[\s\-().]/', '', $value);

        if (preg_match('/^(?:\+?254|0)?([17]\d{8})$/', (string) $digits, $matches) !== 1) {
            return null;
        }

        return '254'.$matches[1];
    }

    public static function isValid(?string $value): bool
    {
        return self::normalize($value) !== null;
    }

    /**
     * Masked for public display, e.g. "2547•••••678".
     */
    public static function mask(?string $value): ?string
    {
        if ($value === null || strlen($value) < 7) {
            return $value;
        }

        return substr($value, 0, 4).str_repeat('•', strlen($value) - 7).substr($value, -3);
    }
}
