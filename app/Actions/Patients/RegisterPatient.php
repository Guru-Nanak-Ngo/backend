<?php

namespace App\Actions\Patients;

use App\Enums\AuditEvent;
use App\Enums\IdentificationType;
use App\Enums\RegistrationStatus;
use App\Exceptions\AppointmentException;
use App\Models\Patient;
use App\Models\PatientCoverage;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Registration\ShaVerification;
use App\Services\Sha\ShaMember;
use Illuminate\Support\Facades\DB;

/**
 * Completes KYC for a patient: manually, or from a verified SHA member.
 */
class RegisterPatient
{
    public function __construct(private AuditLogger $audit, private ShaVerification $sha) {}

    /**
     * @param  'manual'|'sha'  $method
     * @param  array<string, mixed>  $kyc
     */
    public function handle(Patient $patient, string $method, array $kyc, User $actor, ?ShaMember $member = null): Patient
    {
        if ($member) {
            $kyc = [
                ...$kyc,
                'first_name' => $member->firstName,
                'other_names' => $member->middleName,
                'last_name' => $member->lastName,
                'gender' => $member->gender,
                'date_of_birth' => $member->dateOfBirth,
                'identification_type' => $member->identificationType,
                'identification_number' => $member->identificationNumber,
                'county' => $member->county,
                'sub_county' => $member->subCounty,
                'phone' => $kyc['phone'] ?? $patient->phone ?? $member->phone,
            ];
        }

        if (! empty($kyc['identification_number'])) {
            $kyc['identification_number'] = strtoupper(trim($kyc['identification_number']));
            $duplicate = $this->sha->existingPatientWith(IdentificationType::from($kyc['identification_type']), $kyc['identification_number'], $patient);

            if ($duplicate) {
                throw AppointmentException::conflict("Patient {$duplicate->patient_no} is already registered with this identification. Merge this record into it instead.");
            }
        }

        return DB::transaction(function () use ($patient, $method, $kyc, $actor, $member): Patient {
            $patient->update([
                ...$kyc,
                'registration_status' => RegistrationStatus::Registered,
                'registered_at' => now(),
                'registered_by_user_id' => $actor->id,
            ]);

            if ($member) {
                PatientCoverage::query()->updateOrCreate(
                    ['patient_id' => $patient->id, 'provider' => 'sha'],
                    [
                        'member_number' => $member->crNumber,
                        'status' => $member->membershipStatus,
                        'scheme' => $member->scheme,
                        'member_type' => $member->memberType,
                        'source' => 'sha_lookup',
                        'verified_at' => now(),
                        'verified_by' => $actor->id,
                        'payload' => $member->toArray(),
                    ],
                );
            }

            $this->audit->log(AuditEvent::PatientRegistered, $patient, ['registration_status' => 'provisional'], array_filter([
                'registration_status' => 'registered',
                'method' => $method,
                'sha_membership' => $member?->membershipStatus,
            ]), ['registration'], $actor);

            return $patient->refresh();
        });
    }
}
