<?php

namespace App\Actions\Visits;

use App\Enums\AuditEvent;
use App\Enums\HospitalVisitType;
use App\Enums\VisitStatus;
use App\Models\Appointment;
use App\Models\Department;
use App\Models\Patient;
use App\Models\Practitioner;
use App\Models\User;
use App\Models\Visit;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Starts a patient's hospital visit. Idempotent: an already active visit is returned.
 */
class OpenVisit
{
    public function __construct(private AuditLogger $audit) {}

    public function handle(
        Patient $patient,
        HospitalVisitType $type,
        ?User $actor = null,
        ?Appointment $appointment = null,
        ?Department $department = null,
        ?Practitioner $practitioner = null,
        ?string $location = null,
        ?string $notes = null,
    ): Visit {
        return DB::transaction(function () use ($patient, $type, $actor, $appointment, $department, $practitioner, $location, $notes): Visit {
            Patient::query()->whereKey($patient->id)->lockForUpdate()->first();

            $active = Visit::query()->active()->where('patient_id', $patient->id)->first();

            if ($active) {
                return $active;
            }

            $visit = Visit::withoutAuditing(fn () => Visit::query()->create([
                'patient_id' => $patient->id,
                'appointment_id' => $appointment?->id,
                'type' => $type,
                'status' => VisitStatus::Active,
                'department_id' => $department?->id ?? $appointment?->department_id,
                'practitioner_id' => $practitioner?->id ?? $appointment?->practitioner_id,
                'location' => $location,
                'notes' => $notes,
                'opened_by' => $actor?->id,
                'opened_at' => now(),
            ]))->refresh();

            $this->audit->log(AuditEvent::VisitOpened, $visit, null, array_filter([
                'type' => $type->value,
                'patient' => $patient->patient_no,
                'appointment' => $appointment?->reference,
                'location' => $location,
            ]), ['visits'], $actor);

            return $visit;
        });
    }
}
