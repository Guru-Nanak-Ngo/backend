<?php

namespace App\Services\Registration;

use App\Models\Patient;
use App\Support\PhoneNumber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Finds existing patient records that may be the same person.
 *
 *   same identification document          100
 *   same name and date of birth             80
 *   same phone and date of birth            75
 *   similar name and same date of birth     55   (typos: Levenshtein ≤ 2)
 *   same phone and first name               50
 */
class PatientMatcher
{
    public const MIN_SCORE = 50;

    /**
     * @param  array{first_name?: ?string, last_name?: ?string, phone?: ?string, date_of_birth?: ?string, identification_type?: ?string, identification_number?: ?string}  $criteria
     * @return Collection<int, array{patient: Patient, score: int, reasons: list<string>}>
     */
    public function candidates(array $criteria, ?Patient $exclude = null): Collection
    {
        $phone = PhoneNumber::normalize($criteria['phone'] ?? null);
        $dob = empty($criteria['date_of_birth']) ? null : Carbon::parse($criteria['date_of_birth'])->toDateString();
        $idNumber = empty($criteria['identification_number']) ? null : strtoupper(trim($criteria['identification_number']));
        $first = $this->clean($criteria['first_name'] ?? null);
        $last = $this->clean($criteria['last_name'] ?? null);

        if (! $phone && ! $dob && ! $idNumber) {
            return collect();
        }

        return Patient::query()
            ->whereNull('merged_into_id')
            ->when($exclude, fn ($query) => $query->whereKeyNot($exclude->id))
            ->where(fn ($query) => $query
                ->when($idNumber, fn ($inner) => $inner->orWhere('identification_number', $idNumber))
                ->when($phone, fn ($inner) => $inner->orWhere('phone', $phone))
                ->when($dob, fn ($inner) => $inner->orWhereDate('date_of_birth', $dob)))
            ->limit(300)
            ->get()
            ->map(function (Patient $patient) use ($phone, $dob, $idNumber, $first, $last): array {
                $sameDob = $dob && $patient->date_of_birth?->toDateString() === $dob;
                $samePhone = $phone && $patient->phone === $phone;
                $sameFirst = $first && $this->clean($patient->first_name) === $first;
                $sameName = $sameFirst && $last && $this->clean($patient->last_name) === $last;
                $similarName = $first && $last
                    && levenshtein($this->clean($patient->first_name), $first) <= 2
                    && levenshtein($this->clean($patient->last_name), $last) <= 2;

                $rules = [
                    [$idNumber && strtoupper((string) $patient->identification_number) === $idNumber, 100, 'Same identification number'],
                    [$sameName && $sameDob, 80, 'Same name and date of birth'],
                    [$samePhone && $sameDob, 75, 'Same phone number and date of birth'],
                    [! $sameName && $similarName && $sameDob, 55, 'Similar name and same date of birth'],
                    [$samePhone && $sameFirst, 50, 'Same phone number and first name'],
                ];

                $matched = array_values(array_filter($rules, fn (array $rule) => $rule[0]));

                return [
                    'patient' => $patient,
                    'score' => $matched === [] ? 0 : min(100, max(array_column($matched, 1)) + 5 * (count($matched) - 1)),
                    'reasons' => array_column($matched, 2),
                ];
            })
            ->filter(fn (array $candidate) => $candidate['score'] >= self::MIN_SCORE)
            ->sortByDesc('score')
            ->values()
            ->take(10);
    }

    private function clean(?string $value): string
    {
        return mb_strtolower(trim((string) $value));
    }
}
