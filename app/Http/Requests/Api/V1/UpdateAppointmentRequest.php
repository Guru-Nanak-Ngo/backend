<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\VisitType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Details only. Time, status and payment change through their dedicated actions.
 */
class UpdateAppointmentRequest extends FormRequest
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
            'visit_type' => ['sometimes', Rule::enum(VisitType::class)],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'staff_notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
    }
}
