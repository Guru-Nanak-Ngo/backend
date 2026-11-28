<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\VisitType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Staff booking: an existing patient (patient_id) or a new one (patient.*).
 */
class StoreAppointmentRequest extends FormRequest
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
        $newPatient = collect(StorePatientRequest::patientRules('patient.'))
            ->map(fn (array $rules) => array_map(fn ($rule) => $rule === 'required' ? 'required_without:patient_id' : $rule, $rules))
            ->all();

        return [
            'patient_id' => ['nullable', 'string', Rule::exists('patients', 'ulid')->whereNull('deleted_at')],
            'patient' => ['required_without:patient_id', 'prohibits:patient_id', 'array'],
            ...$newPatient,
            'practitioner' => ['required_without:department', 'nullable', 'string', Rule::exists('practitioners', 'ulid')],
            'department' => ['required_without:practitioner', 'nullable', 'string', Rule::exists('departments', 'slug')],
            'start_at' => ['required', 'date'],
            'visit_type' => ['nullable', Rule::enum(VisitType::class)],
            'reason' => ['nullable', 'string', 'max:1000'],
            'staff_notes' => ['nullable', 'string', 'max:5000'],
            'walk_in' => ['nullable', 'boolean'],
        ];
    }
}
