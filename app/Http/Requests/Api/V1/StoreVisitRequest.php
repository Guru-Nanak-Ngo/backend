<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\HospitalVisitType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Open a visit for a walk-in, an emergency or an admission.
 */
class StoreVisitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'patient_id' => ['required', 'string', Rule::exists('patients', 'ulid')->whereNull('deleted_at')],
            'type' => ['required', Rule::enum(HospitalVisitType::class)],
            'department' => ['nullable', 'string', Rule::exists('departments', 'slug')],
            'practitioner' => ['nullable', 'string', Rule::exists('practitioners', 'ulid')],
            'location' => ['nullable', 'string', 'max:150'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
