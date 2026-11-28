<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\Gender;
use App\Enums\IdentificationType;
use App\Rules\KenyanPhone;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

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
            "{$prefix}identification_type" => ['nullable', 'required_with:'.$prefix.'identification_number', Rule::enum(IdentificationType::class)],
            "{$prefix}identification_number" => ['nullable', 'string', 'max:30'],
            "{$prefix}nationality" => ['nullable', 'string', 'size:2'],
            "{$prefix}address" => ['nullable', 'string', 'max:500'],
            "{$prefix}county" => ['nullable', 'string', 'max:60'],
            "{$prefix}sub_county" => ['nullable', 'string', 'max:60'],
            "{$prefix}occupation" => ['nullable', 'string', 'max:100'],
            "{$prefix}marital_status" => ['nullable', Rule::in(['single', 'married', 'divorced', 'widowed', 'separated'])],
            "{$prefix}next_of_kin_name" => ['nullable', 'string', 'max:150'],
            "{$prefix}next_of_kin_phone" => ['nullable', 'string', new KenyanPhone],
            "{$prefix}next_of_kin_relationship" => ['nullable', 'string', 'max:50'],
        ];
    }

    /**
     * Accept the legacy `national_id` field as a National ID identification.
     */
    protected function prepareForValidation(): void
    {
        self::mapLegacyNationalId($this);
    }

    public static function mapLegacyNationalId(FormRequest $request): void
    {
        if ($request->filled('national_id') && ! $request->filled('identification_number')) {
            $request->merge([
                'identification_type' => IdentificationType::NationalId->value,
                'identification_number' => $request->input('national_id'),
            ]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...($this->boolean('complete_registration') ? RegisterPatientRequest::kycRules() : self::patientRules()),
            'source' => ['nullable', Rule::in(['staff', 'walk_in'])],
            'complete_registration' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isEmpty() && $this->boolean('complete_registration')) {
                RegisterPatientRequest::assertIdentificationForAdults($validator, $this->input('date_of_birth'), $this->input('identification_number'));
            }
        }];
    }
}
