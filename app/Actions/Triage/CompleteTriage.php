<?php

namespace App\Actions\Triage;

use App\Enums\AuditEvent;
use App\Enums\TriagePriority;
use App\Enums\TriageStatus;
use App\Exceptions\AppointmentException;
use App\Models\User;
use App\Models\Visit;
use App\Services\AuditLogger;

/**
 * The nurse confirms (or overrides, with a reason) the suggested priority. The patient
 * then appears in the doctor's queue. Can be repeated to re-triage.
 */
class CompleteTriage
{
    public function __construct(private AuditLogger $audit) {}

    public function handle(Visit $visit, TriagePriority $priority, User $actor, ?string $overrideReason = null, ?string $chiefComplaint = null): Visit
    {
        if (! $visit->isActive()) {
            throw AppointmentException::rule('Only an active visit can be triaged.');
        }

        $latest = $visit->latestVitals;

        if ($latest === null) {
            throw AppointmentException::rule('Record the patient\'s vitals before completing triage.');
        }

        $isOverride = $priority !== $latest->suggested_priority;

        if ($isOverride && blank($overrideReason)) {
            throw AppointmentException::rule("The suggested priority is {$latest->suggested_priority->value}. Give a reason to choose {$priority->value} instead.");
        }

        $previous = $visit->triage_priority;

        Visit::withoutAuditing(fn () => $visit->update([
            'triage_status' => TriageStatus::Done,
            'triage_priority' => $priority,
            'suggested_priority' => $latest->suggested_priority,
            'triage_override_reason' => $isOverride ? $overrideReason : null,
            'chief_complaint' => $chiefComplaint ?? $visit->chief_complaint,
            'triaged_by' => $actor->id,
            'triaged_at' => now(),
        ]));

        $this->audit->log(AuditEvent::TriageCompleted, $visit, $previous ? ['priority' => $previous->value] : null, array_filter([
            'priority' => $priority->value,
            'suggested' => $latest->suggested_priority->value,
            'override_reason' => $isOverride ? $overrideReason : null,
            'early_warning_score' => $latest->early_warning_score,
        ], fn ($value) => $value !== null), ['triage'], $actor);

        return $visit->refresh();
    }
}
