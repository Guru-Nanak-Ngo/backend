<?php

namespace Database\Seeders;

use App\Enums\AppointmentChannel;
use App\Enums\AppointmentStatus;
use App\Enums\IdentificationType;
use App\Enums\RegistrationStatus;
use App\Models\Appointment;
use App\Models\AppointmentStatusChange;
use App\Models\Patient;
use App\Models\PatientCoverage;
use App\Models\Practitioner;
use App\Services\Availability\AvailabilityService;
use App\Services\Availability\Slot;
use App\Services\Sha\MockShaGateway;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Registration test data: SHA cover for most registered patients, provisional patients
 * with appointments today/tomorrow (the reception queue), and typo duplicates to merge.
 * Idempotent: skipped once any coverage exists.
 */
class RegistrationSeeder extends Seeder
{
    public const QUEUE_SIZE = 15;

    public const DUPLICATES = 3;

    public function run(MockShaGateway $sha, AvailabilityService $availability): void
    {
        if (PatientCoverage::query()->exists()) {
            return;
        }

        Patient::withoutAuditing(fn () => Appointment::withoutAuditing(function () use ($sha, $availability): void {
            $this->seedCoverage($sha);
            $this->seedDuplicates();
            $this->seedQueue($availability);
        }));
    }

    private function seedCoverage(MockShaGateway $sha): void
    {
        Patient::query()
            ->where('registration_status', RegistrationStatus::Registered)
            ->where('identification_type', IdentificationType::NationalId)
            ->whereNotNull('identification_number')
            ->get()
            ->filter(fn (Patient $patient) => crc32($patient->ulid) % 10 < 6)
            ->each(function (Patient $patient) use ($sha): void {
                $member = $sha->member(IdentificationType::NationalId, $patient->identification_number);

                PatientCoverage::query()->create([
                    'patient_id' => $patient->id,
                    'provider' => 'sha',
                    'member_number' => $member->crNumber,
                    'status' => $member->membershipStatus,
                    'scheme' => $member->scheme,
                    'member_type' => $member->memberType,
                    'source' => 'sha_lookup',
                    'verified_at' => now()->subDays(crc32($patient->ulid) % 300),
                    'payload' => $member->toArray(),
                ]);
            });
    }

    /**
     * Online bookings by people already on file, with their name misspelled.
     */
    private function seedDuplicates(): void
    {
        Patient::query()->where('registration_status', RegistrationStatus::Registered)->whereNotNull('date_of_birth')
            ->orderBy('id')->limit(self::DUPLICATES)->get()
            ->each(fn (Patient $original) => Patient::factory()->fromPublicBooking()->create([
                'first_name' => $original->first_name,
                'last_name' => substr($original->last_name, 0, -1).(str_ends_with($original->last_name, 'h') ? 'x' : 'h'),
                'phone' => $original->phone,
                'date_of_birth' => $original->date_of_birth,
                'gender' => $original->gender,
            ]));
    }

    /**
     * Provisional patients (new + the duplicates) booked into open slots today and tomorrow.
     */
    private function seedQueue(AvailabilityService $availability): void
    {
        $provisional = Patient::query()->where('registration_status', RegistrationStatus::Provisional)
            ->whereDoesntHave('appointments', fn ($query) => $query->where('start_at', '>=', now()->startOfDay()))
            ->limit(self::QUEUE_SIZE)->get();

        while ($provisional->count() < self::QUEUE_SIZE) {
            $provisional->push(Patient::factory()->fromPublicBooking()->create());
        }

        $slots = Practitioner::query()->with('department')->where('is_active', true)->get()
            ->flatMap(fn (Practitioner $practitioner) => $availability->forPractitioner($practitioner, CarbonImmutable::today(), CarbonImmutable::tomorrow()))
            ->filter(fn (Slot $slot) => $slot->remaining() > 0)
            ->shuffle(42)
            ->values();

        foreach ($provisional->values() as $index => $patient) {
            $slot = $slots->get($index);

            if ($slot === null) {
                break;
            }

            $practitioner = Practitioner::query()->find($slot->practitionerId);
            $appointment = Appointment::query()->create([
                'reference' => Appointment::generateReference(),
                'patient_id' => $patient->id,
                'department_id' => $practitioner->department_id,
                'practitioner_id' => $practitioner->id,
                'start_at' => $slot->start,
                'end_at' => $slot->end,
                'visit_type' => 'new',
                'channel' => AppointmentChannel::PublicWeb,
                'status' => AppointmentStatus::Approved,
                'approved_at' => now(),
                'payment_status' => 'not_required',
            ]);

            AppointmentStatusChange::query()->create([
                'appointment_id' => $appointment->id, 'event' => 'booked', 'to_status' => AppointmentStatus::Pending, 'actor_type' => 'patient',
            ]);
            AppointmentStatusChange::query()->create([
                'appointment_id' => $appointment->id, 'event' => 'approved', 'from_status' => AppointmentStatus::Pending, 'to_status' => AppointmentStatus::Approved, 'actor_type' => 'staff',
            ]);
        }
    }
}
