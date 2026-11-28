<?php

namespace App\Http\Resources;

use App\Http\Controllers\Api\V1\TriageController;
use App\Models\Consultation;
use App\Models\ConsultationSegment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Consultation
 */
class ConsultationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();

        return [
            'id' => $this->ulid,
            'status' => $this->status->value,
            'language' => $this->language,
            'appointment' => $this->whenLoaded('appointment', fn () => [
                'id' => $this->appointment->ulid,
                'reference' => $this->appointment->reference,
                'start_at' => $this->appointment->start_at->toIso8601String(),
                'status' => $this->appointment->status->value,
            ]),
            'patient' => $this->whenLoaded('patient', fn () => [
                'id' => $this->patient->ulid,
                'patient_no' => $this->patient->patient_no,
                'full_name' => $this->patient->fullName(),
                'gender' => $this->patient->gender?->value,
                'age' => $this->patient->date_of_birth?->age,
            ]),
            'practitioner' => $this->whenLoaded('practitioner', fn () => ['id' => $this->practitioner->ulid, 'name' => $this->practitioner->displayName()]),
            'context' => $this->when($this->relationLoaded('visit') && $this->visit !== null, fn () => [
                'visit_no' => $this->visit->visit_no,
                'triage' => TriageController::triageSummary($this->visit),
                'latest_vitals' => $this->visit->latestVitals ? (new VitalSignResource($this->visit->latestVitals))->resolve($request) : null,
            ]),
            'consent' => [
                'confirmed' => $this->consent_confirmed_at !== null,
                'confirmed_at' => $this->consent_confirmed_at?->toIso8601String(),
            ],
            'started_at' => $this->started_at->toIso8601String(),
            'ended_at' => $this->ended_at?->toIso8601String(),
            'next_sequence' => $this->whenLoaded('segments', fn () => $this->segments->isEmpty() ? 0 : $this->segments->max('sequence') + 1),
            'transcript' => $this->whenLoaded('segments', fn () => [
                'text' => $this->transcript(),
                'segments' => $this->segments->map(fn (ConsultationSegment $segment) => [
                    'sequence' => $segment->sequence,
                    'source' => $segment->source,
                    'text' => $segment->text,
                    'duration_ms' => $segment->duration_ms,
                    'confidence' => $segment->confidence,
                    'received_at' => $segment->received_at->toIso8601String(),
                ])->values(),
            ]),
            'draft_notes' => $this->draft_notes,
            'final_notes' => $this->final_notes,
            'ai' => [
                'model' => $this->ai_model,
                'generated_at' => $this->ai_generated_at?->toIso8601String(),
                'error' => $this->ai_error,
            ],
            'signed' => $this->signed_at ? ['by' => $this->signer?->name, 'at' => $this->signed_at->toIso8601String()] : null,
            'allowed_actions' => $viewer ? $this->allowedActions($viewer) : [],
        ];
    }

    /**
     * @return list<string>
     */
    private function allowedActions(User $viewer): array
    {
        if (! $viewer->can('conduct', $this->resource)) {
            return [];
        }

        return match ($this->status->value) {
            'awaiting_consent' => ['confirm_consent'],
            'recording' => ['stream_audio', 'add_text', 'pause', 'stop', 'generate_draft'],
            'paused' => ['resume', 'add_text', 'stop'],
            'draft_ready' => ['edit_notes', 'generate_draft', 'sign'],
            'failed' => ['generate_draft', 'edit_notes', 'sign'],
            default => [],
        };
    }
}
