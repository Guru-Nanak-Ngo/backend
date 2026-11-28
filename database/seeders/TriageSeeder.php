<?php

namespace Database\Seeders;

use App\Actions\Triage\CompleteTriage;
use App\Actions\Triage\RecordVitals;
use App\Enums\AppointmentChannel;
use App\Enums\AppointmentStatus;
use App\Enums\HospitalVisitType;
use App\Enums\RegistrationStatus;
use App\Models\Appointment;
use App\Models\AppointmentStatusChange;
use App\Models\Patient;
use App\Models\Practitioner;
use App\Models\User;
use App\Models\Visit;
use App\Models\VitalSign;
use App\Services\Availability\AvailabilityService;
use App\Services\Availability\Slot;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Triage test data: vitals for patients in the hospital (some triaged, some waiting)
 * and checked-in appointments today so the doctor queue has patients by priority.
 * Idempotent: skipped once any vitals exist.
 */
class TriageSeeder extends Seeder
{
    /**
     * Observation profiles: normal, fever, hypertensive, hypoxic/septic.
     *
     * @var list<array<string, mixed>>
     */
    public const PROFILES = [
        ['temperature_c' => 36.7, 'pulse_bpm' => 74, 'respiratory_rate' => 16, 'systolic_bp' => 118, 'diastolic_bp' => 76, 'spo2' => 98, 'consciousness' => 'alert', 'weight_kg' => 68, 'height_cm' => 170, 'pain_score' => 2],
        ['temperature_c' => 38.6, 'pulse_bpm' => 104, 'respiratory_rate' => 20, 'systolic_bp' => 124, 'diastolic_bp' => 80, 'spo2' => 97, 'consciousness' => 'alert', 'weight_kg' => 61, 'height_cm' => 162, 'pain_score' => 4],
        ['temperature_c' => 36.9, 'pulse_bpm' => 88, 'respiratory_rate' => 18, 'systolic_bp' => 168, 'diastolic_bp' => 102, 'spo2' => 97, 'consciousness' => 'alert', 'weight_kg' => 92, 'height_cm' => 172, 'blood_glucose_mmol' => 12.4],
        ['temperature_c' => 39.4, 'pulse_bpm' => 126, 'respiratory_rate' => 26, 'systolic_bp' => 98, 'diastolic_bp' => 60, 'spo2' => 90, 'consciousness' => 'alert', 'weight_kg' => 55, 'height_cm' => 158, 'pain_score' => 6],
    ];

    public const CHECKED_IN_TODAY = 6;

    public function run(RecordVitals $record, CompleteTriage $complete, AvailabilityService $availability): void
    {
        $nurse = User::role('nurse')->where('status', 'active')->orderBy('id')->first();

        if ($nurse === null || VitalSign::query()->exists()) {
            return;
        }

        Visit::withoutAuditing(fn () => VitalSign::withoutAuditing(fn () => Appointment::withoutAuditing(function () use ($record, $complete, $availability, $nurse): void {
            $this->seedCheckedInToday($availability);

            Visit::query()->active()->with('patient')->orderBy('id')->get()->values()
                ->each(function (Visit $visit, int $index) use ($record, $complete, $nurse): void {
                    if ($index % 3 === 2) {
                        return;
                    }

                    $vitals = $record->handle($visit, self::PROFILES[$index % count(self::PROFILES)], $nurse, chiefComplaint: ['Headache', 'Fever and chills', 'Dizziness', 'Difficulty breathing'][$index % 4]);
                    $complete->handle($visit, $vitals->suggested_priority, $nurse);
                });
        })));
    }

    /**
     * Registered patients checked in today, each with an open visit.
     */
    private function seedCheckedInToday(AvailabilityService $availability): void
    {
        $slot = Practitioner::query()->with('department')->where('is_active', true)->get()
            ->flatMap(fn (Practitioner $practitioner) => $availability->forPractitioner($practitioner, CarbonImmutable::today(), CarbonImmutable::today()->addDays(6)))
            ->filter(fn (Slot $slot) => $slot->remaining() > 0)
            ->groupBy('practitionerId')
            ->first();

        if ($slot === null) {
            return;
        }

        $patients = Patient::query()->where('registration_status', RegistrationStatus::Registered)
            ->whereDoesntHave('visits', fn ($query) => $query->active())
            ->inRandomOrder(7)->limit(self::CHECKED_IN_TODAY)->get();
        $practitioner = Practitioner::query()->find($slot->first()->practitionerId);
        $today = CarbonImmutable::today()->setTime(8, 0);

        foreach ($patients->values() as $index => $patient) {
            $start = $today->addMinutes(30 * $index);
            $appointment = Appointment::query()->create([
                'reference' => Appointment::generateReference(),
                'patient_id' => $patient->id,
                'department_id' => $practitioner->department_id,
                'practitioner_id' => $practitioner->id,
                'start_at' => $start,
                'end_at' => $start->addMinutes(30),
                'visit_type' => 'new',
                'channel' => AppointmentChannel::Staff,
                'status' => AppointmentStatus::CheckedIn,
                'approved_at' => now()->subDay(),
                'checked_in_at' => now()->subMinutes(10 * (self::CHECKED_IN_TODAY - $index)),
                'queue_number' => $index + 1,
                'payment_status' => 'not_required',
            ]);

            foreach ([['booked', null, 'approved'], ['checked_in', 'approved', 'checked_in']] as [$event, $from, $to]) {
                AppointmentStatusChange::query()->create(['appointment_id' => $appointment->id, 'event' => $event, 'from_status' => $from, 'to_status' => $to, 'actor_type' => 'staff']);
            }

            Visit::query()->create([
                'patient_id' => $patient->id,
                'appointment_id' => $appointment->id,
                'type' => HospitalVisitType::Outpatient,
                'status' => 'active',
                'department_id' => $practitioner->department_id,
                'practitioner_id' => $practitioner->id,
                'opened_at' => $appointment->checked_in_at,
            ]);
        }
    }
}
