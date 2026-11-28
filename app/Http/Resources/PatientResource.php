<?php

namespace App\Http\Resources;

use App\Models\Patient;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Patient
 */
class PatientResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'patient_no' => $this->patient_no,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'other_names' => $this->other_names,
            'full_name' => $this->fullName(),
            'gender' => $this->gender?->value,
            'date_of_birth' => $this->date_of_birth?->toDateString(),
            'age' => $this->date_of_birth?->age,
            'phone' => $this->phone,
            'email' => $this->email,
            'identification' => $this->identification_number ? [
                'type' => $this->identification_type?->value,
                'number' => $this->identification_number,
            ] : null,
            'national_id' => $this->identification_type?->value === 'national_id' ? $this->identification_number : null,
            'nationality' => $this->nationality,
            'address' => $this->address,
            'county' => $this->county,
            'sub_county' => $this->sub_county,
            'occupation' => $this->occupation,
            'marital_status' => $this->marital_status,
            'next_of_kin' => [
                'name' => $this->next_of_kin_name,
                'phone' => $this->next_of_kin_phone,
                'relationship' => $this->next_of_kin_relationship,
            ],
            'source' => $this->source->value,
            'has_portal_account' => $this->user_id !== null,
            'registration_status' => $this->registration_status->value,
            'registered_at' => $this->registered_at?->toIso8601String(),
            'coverages' => $this->whenLoaded('coverages', fn () => $this->coverages->map(fn ($coverage) => [
                'provider' => $coverage->provider,
                'member_number' => $coverage->member_number,
                'status' => $coverage->status->value,
                'scheme' => $coverage->scheme,
                'member_type' => $coverage->member_type,
                'source' => $coverage->source,
                'verified_at' => $coverage->verified_at?->toIso8601String(),
            ])->values()),
            'merged_into' => $this->when($this->merged_into_id !== null, fn () => [
                'id' => $this->mergedInto?->ulid,
                'patient_no' => $this->mergedInto?->patient_no,
            ]),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
