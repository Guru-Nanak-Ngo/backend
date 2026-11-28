<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\ScheduleExceptionType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreScheduleExceptionRequest extends FormRequest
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
            'practitioner_id' => ['nullable', 'string', Rule::exists('practitioners', 'ulid')],
            'date' => ['required', 'date', 'after_or_equal:today'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date', 'before_or_equal:'.now()->addYear()->toDateString()],
            'type' => ['required', Rule::enum(ScheduleExceptionType::class)],
            'start_time' => [
                Rule::requiredIf($this->input('type') === ScheduleExceptionType::ExtraHours->value),
                'nullable', 'date_format:H:i', 'required_with:end_time',
            ],
            'end_time' => ['nullable', 'date_format:H:i', 'required_with:start_time', 'after:start_time'],
            'reason' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'start_time.required' => 'Extra hours need a start and end time.',
        ];
    }
}
