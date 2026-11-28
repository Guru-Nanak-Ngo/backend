<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateMyPatientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Patients may update their contact details only; identity fields are changed by staff.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return collect(StorePatientRequest::patientRules())
            ->only(['phone', 'email', 'address', 'next_of_kin_name', 'next_of_kin_phone', 'next_of_kin_relationship'])
            ->map(fn (array $rules) => ['sometimes', ...$rules])
            ->all();
    }
}
