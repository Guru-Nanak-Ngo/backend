<?php

namespace App\Http\Requests\Api\V1;

use App\Services\Settings;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Complete KYC. With method=sha the verified SHA member supplies names, gender,
 * date of birth, identification and county; staff add the rest.
 */
class RegisterPatientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        StorePatientRequest::mapLegacyNationalId($this);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'method' => ['required', Rule::in(['manual', 'sha'])],
            'sha_request_id' => ['required_if:method,sha', 'nullable', 'string'],
            ...self::kycRules($this->input('method') === 'sha'),
        ];
    }

    /**
     * Required KYC. Fields SHA provides are optional when registering from SHA.
     *
     * @return array<string, mixed>
     */
    public static function kycRules(bool $fromSha = false, string $prefix = ''): array
    {
        $base = StorePatientRequest::patientRules($prefix);
        $required = $fromSha
            ? ['next_of_kin_name', 'next_of_kin_phone']
            : ['first_name', 'last_name', 'gender', 'date_of_birth', 'phone', 'county', 'next_of_kin_name', 'next_of_kin_phone'];

        foreach ($base as $field => $rules) {
            $name = substr($field, strlen($prefix));
            $rules = array_values(array_filter($rules, fn ($rule) => $rule !== 'nullable' && $rule !== 'required'));
            $base[$field] = in_array($name, $required, true) ? ['required', ...$rules] : ['nullable', ...$rules];
        }

        return $base;
    }

    /**
     * Adults must present an identification document (manual registration).
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || $this->input('method') === 'sha') {
                return;
            }

            self::assertIdentificationForAdults($validator, $this->input('date_of_birth'), $this->input('identification_number'));
        }];
    }

    public static function assertIdentificationForAdults(Validator $validator, ?string $dateOfBirth, ?string $identification, string $prefix = ''): void
    {
        $settings = app(Settings::class);

        if (! $settings->get('registration.require_identification_for_adults') || ! $dateOfBirth || filled($identification)) {
            return;
        }

        $adultAge = (int) $settings->get('registration.adult_age');

        if (Carbon::parse($dateOfBirth)->age >= $adultAge) {
            $validator->errors()->add($prefix.'identification_number', "Patients aged {$adultAge} and over must provide an identification document.");
        }
    }
}
