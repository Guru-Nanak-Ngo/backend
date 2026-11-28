<?php

namespace App\Services\Tags;

use App\Models\PatientTag;

/**
 * Turns whatever a scanner produced into a tag.
 *
 *  - QR / typed code: "GNH-TAG-000123", "gnh tag 123", "GNHTAG000123"
 *  - RFID UID from keyboard-wedge readers or phone NFC: "04:A1:B2:C3:D4:E5:F6",
 *    "04a1b2c3d4e5f6", "04-A1-B2..." and decimal output ("2712847316")
 */
class TagResolver
{
    public function resolve(string $value): ?PatientTag
    {
        $code = $this->normalizeCode($value);

        if ($code !== null) {
            return PatientTag::query()->where('code', $code)->first();
        }

        $candidates = $this->uidCandidates($value);

        return $candidates === [] ? null : PatientTag::query()->whereIn('rfid_uid', $candidates)->first();
    }

    /**
     * Canonical code (GNH-TAG-000123) or null when the value is not a tag code.
     */
    public function normalizeCode(string $value): ?string
    {
        $compact = strtoupper(preg_replace('/[\s\-_]/', '', $value));

        if (preg_match('/^GNHTAG0*(\d{1,9})$/', $compact, $matches) !== 1) {
            return null;
        }

        return PatientTag::CODE_PREFIX.str_pad($matches[1], 6, '0', STR_PAD_LEFT);
    }

    /**
     * Canonical RFID UID: uppercase hex without separators, or null when invalid.
     */
    public function normalizeUid(string $value): ?string
    {
        $hex = strtoupper(preg_replace('/[\s:\-]/', '', trim($value)));

        return preg_match('/^[0-9A-F]{4,32}$/', $hex) === 1 ? $hex : null;
    }

    /**
     * Possible stored forms of a scanned UID. Digit-only input may be a decimal
     * rendering of the UID, as many keyboard-wedge readers emit.
     *
     * @return list<string>
     */
    private function uidCandidates(string $value): array
    {
        $hex = $this->normalizeUid($value);

        if ($hex === null) {
            return [];
        }

        $candidates = [$hex];

        if (ctype_digit($hex) && strlen($hex) <= 15) {
            $fromDecimal = strtoupper(dechex((int) $hex));
            $candidates[] = strlen($fromDecimal) % 2 ? '0'.$fromDecimal : $fromDecimal;
        }

        return array_values(array_unique($candidates));
    }
}
