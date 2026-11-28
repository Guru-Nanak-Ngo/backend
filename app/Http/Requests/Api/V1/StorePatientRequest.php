<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\Gender;
use App\Rules\KenyanPhone;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePatientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Shared by staff registration and inline patient creation during booking.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public static function patientRules(string $prefix = ''): array
    {
        return [
            "{$prefix}first_name" => ['required', 'string', 'max:80'],
            "{$prefix}last_name" => ['required', 'string', 'max:80'],
            "{$prefix}other_names" => ['nullable', 'string', 'max:120'],
            "{$prefix}gender" => ['nullable', Rule::enum(Gender::class)],
            "{$prefix}date_of_birth" => ['nullable', 'date', 'before_or_equal:today', 'after:1900-01-01'],
            "{$prefix}phone" => ['required', 'string', new KenyanPhone],
            "{$prefix}email" => ['nullable', 'string', 'email', 'max:255'],
            "{$prefix}national_id" => ['nullable', 'string', 'max:30'],
            "{$prefix}address" => ['nullable', 'string', 'max:500'],
            "{$prefix}next_of_kin_name" => ['nullable', 'string', 'max:150'],
            "{$prefix}next_of_kin_phone" => ['nullable', 'string', new KenyanPhone],
            "{$prefix}next_of_kin_relationship" => ['nullable', 'string', 'max:50'],
        ];
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...self::patientRules(),
            'source' => ['nullable', Rule::in(['staff', 'walk_in'])],
        ];
    }
}
