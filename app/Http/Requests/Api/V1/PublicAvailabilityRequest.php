<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PublicAvailabilityRequest extends FormRequest
{
    public const MAX_RANGE_DAYS = 14;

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
            'department' => ['required', 'string', Rule::exists('departments', 'slug')],
            'practitioner' => ['nullable', 'string', Rule::exists('practitioners', 'ulid')],
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from', function (string $attribute, mixed $value, \Closure $fail): void {
                if (now()->parse($this->input('date_from'))->diffInDays(now()->parse($value)) >= self::MAX_RANGE_DAYS) {
                    $fail('The date range may not exceed '.self::MAX_RANGE_DAYS.' days.');
                }
            }],
        ];
    }
}
