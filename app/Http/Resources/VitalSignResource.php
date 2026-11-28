<?php

namespace App\Http\Resources;

use App\Models\VitalSign;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin VitalSign
 */
class VitalSignResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'recorded_at' => $this->recorded_at->toIso8601String(),
            'recorded_by' => $this->whenLoaded('recorder', fn () => $this->recorder?->name),
            'temperature_c' => $this->temperature_c,
            'pulse_bpm' => $this->pulse_bpm,
            'respiratory_rate' => $this->respiratory_rate,
            'blood_pressure' => $this->systolic_bp ? ['systolic' => $this->systolic_bp, 'diastolic' => $this->diastolic_bp, 'display' => "{$this->systolic_bp}/{$this->diastolic_bp}"] : null,
            'spo2' => $this->spo2,
            'on_supplemental_oxygen' => $this->on_supplemental_oxygen,
            'weight_kg' => $this->weight_kg,
            'height_cm' => $this->height_cm,
            'bmi' => $this->bmi,
            'pain_score' => $this->pain_score,
            'blood_glucose_mmol' => $this->blood_glucose_mmol,
            'muac_cm' => $this->muac_cm,
            'consciousness' => $this->consciousness?->value,
            'notes' => $this->notes,
            'early_warning_score' => $this->early_warning_score,
            'warning_level' => $this->warning_level?->value,
            'flags' => $this->flags ?? [],
            'suggested_priority' => $this->suggested_priority->value,
        ];
    }
}
