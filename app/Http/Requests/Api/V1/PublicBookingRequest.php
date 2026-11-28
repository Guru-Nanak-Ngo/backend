<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\Gender;
use App\Enums\VisitType;
use App\Rules\KenyanPhone;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PublicBookingRequest extends FormRequest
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
            'first_name' => ['required', 'string', 'max:80'],
            'last_name' => ['required', 'string', 'max:80'],
            'other_names' => ['nullable', 'string', 'max:120'],
            'gender' => ['nullable', Rule::enum(Gender::class)],
            'date_of_birth' => ['required', 'date', 'before_or_equal:today', 'after:1900-01-01'],
            'phone' => ['required', 'string', new KenyanPhone],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'department' => ['required', 'string', Rule::exists('departments', 'slug')],
            'practitioner' => ['nullable', 'string', Rule::exists('practitioners', 'ulid')],
            'start_at' => ['required', 'date', 'after:now'],
            'visit_type' => ['nullable', Rule::enum(VisitType::class)],
            'reason' => ['nullable', 'string', 'max:1000'],
            'consent' => ['accepted'],
            'website' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'consent.accepted' => 'Please accept the terms to book an appointment.',
            'website.prohibited' => 'Your booking could not be processed.',
        ];
    }
}
