<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\VisitType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMyAppointmentRequest extends FormRequest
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
            'practitioner' => ['required_without:department', 'nullable', 'string', Rule::exists('practitioners', 'ulid')],
            'department' => ['required_without:practitioner', 'nullable', 'string', Rule::exists('departments', 'slug')],
            'start_at' => ['required', 'date', 'after:now'],
            'visit_type' => ['nullable', Rule::enum(VisitType::class)],
            'reason' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
