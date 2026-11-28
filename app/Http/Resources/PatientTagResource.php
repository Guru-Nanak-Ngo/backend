<?php

namespace App\Http\Resources;

use App\Models\PatientTag;
use App\Models\TagAssignment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PatientTag
 */
class PatientTagResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $current = $this->relationLoaded('currentAssignment') ? $this->currentAssignment : null;

        return [
            'id' => $this->ulid,
            'code' => $this->code,
            'qr_payload' => $this->code,
            'rfid_uid' => $this->rfid_uid,
            'has_rfid' => $this->rfid_uid !== null,
            'label' => $this->label,
            'status' => $this->status->value,
            'lost_at' => $this->lost_at?->toIso8601String(),
            'paired_to' => $current?->isActive() ? $this->assignment($current) : null,
            'history' => $this->whenLoaded('assignments', fn () => $this->assignments->sortByDesc('id')->values()->map(fn (TagAssignment $assignment) => $this->assignment($assignment))),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function assignment(TagAssignment $assignment): array
    {
        return [
            'patient' => [
                'id' => $assignment->patient->ulid,
                'patient_no' => $assignment->patient->patient_no,
                'full_name' => $assignment->patient->fullName(),
            ],
            'visit' => $assignment->visit ? ['id' => $assignment->visit->ulid, 'visit_no' => $assignment->visit->visit_no] : null,
            'assigned_at' => $assignment->assigned_at->toIso8601String(),
            'assigned_by' => $assignment->assignedBy?->name,
            'released_at' => $assignment->released_at?->toIso8601String(),
            'released_by' => $assignment->releasedBy?->name,
            'release_reason' => $assignment->release_reason?->value,
        ];
    }
}
