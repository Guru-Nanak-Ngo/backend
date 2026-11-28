<?php

namespace App\Http\Resources;

use App\Http\Controllers\Api\V1\TriageController;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Visit
 */
class VisitResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var User|null $viewer */
        $viewer = $request->user();
        $end = $this->closed_at ?? now();

        return [
            'id' => $this->ulid,
            'visit_no' => $this->visit_no,
            'type' => $this->type->value,
            'status' => $this->status->value,
            'patient' => $this->whenLoaded('patient', fn () => [
                'id' => $this->patient->ulid,
                'patient_no' => $this->patient->patient_no,
                'full_name' => $this->patient->fullName(),
                'gender' => $this->patient->gender?->value,
                'age' => $this->patient->date_of_birth?->age,
                'phone' => $this->patient->phone,
            ]),
            'appointment' => $this->whenLoaded('appointment', fn () => $this->appointment ? [
                'id' => $this->appointment->ulid,
                'reference' => $this->appointment->reference,
                'start_at' => $this->appointment->start_at->toIso8601String(),
                'status' => $this->appointment->status->value,
            ] : null),
            'department' => $this->whenLoaded('department', fn () => $this->department ? ['slug' => $this->department->slug, 'name' => $this->department->name] : null),
            'practitioner' => $this->whenLoaded('practitioner', fn () => $this->practitioner ? ['id' => $this->practitioner->ulid, 'name' => $this->practitioner->displayName()] : null),
            'location' => $this->location,
            'notes' => $this->notes,
            'opened_at' => $this->opened_at->toIso8601String(),
            'opened_by' => $this->whenLoaded('openedBy', fn () => $this->openedBy ? ['name' => $this->openedBy->name] : null),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'closed_by' => $this->whenLoaded('closedBy', fn () => $this->closedBy ? ['name' => $this->closedBy->name] : null),
            'checkout_reason' => $this->checkout_reason,
            'active_tags' => $this->whenLoaded('activeTagAssignments', fn () => $this->activeTagAssignments->map(fn ($assignment) => [
                'id' => $assignment->tag->ulid,
                'code' => $assignment->tag->code,
                'has_rfid' => $assignment->tag->rfid_uid !== null,
                'assigned_at' => $assignment->assigned_at->toIso8601String(),
            ])->values()),
            'triage' => TriageController::triageSummary($this->resource),
            'latest_vitals' => $this->whenLoaded('latestVitals', fn () => $this->latestVitals ? (new VitalSignResource($this->latestVitals))->resolve($request) : null),
            'duration_minutes' => (int) $this->opened_at->diffInMinutes($end),
            'allowed_actions' => $viewer ? array_values(array_filter([
                $viewer->can('update', $this->resource) ? 'update' : null,
                $this->isActive() && $viewer->can('vitals.record') ? 'record_vitals' : null,
                $this->isActive() && $viewer->can('triage.perform') && $this->latestVitals()->exists() ? 'complete_triage' : null,
                $this->isActive() && $viewer->can('checkout', $this->resource) ? 'checkout' : null,
            ])) : [],
        ];
    }
}
