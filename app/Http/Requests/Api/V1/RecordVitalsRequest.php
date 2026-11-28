<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\Consciousness;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Physiologically plausible ranges catch typos (e.g. 370 instead of 37.0).
 */
class RecordVitalsRequest extends FormRequest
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
            'temperature_c' => ['nullable', 'numeric', 'between:30,45'],
            'pulse_bpm' => ['nullable', 'integer', 'between:20,250'],
            'respiratory_rate' => ['nullable', 'integer', 'between:4,80'],
            'systolic_bp' => ['nullable', 'integer', 'between:50,300', 'required_with:diastolic_bp'],
            'diastolic_bp' => ['nullable', 'integer', 'between:20,200', 'required_with:systolic_bp', 'lt:systolic_bp'],
            'spo2' => ['nullable', 'integer', 'between:50,100'],
            'on_supplemental_oxygen' => ['nullable', 'boolean'],
            'weight_kg' => ['nullable', 'numeric', 'between:0.3,400'],
            'height_cm' => ['nullable', 'numeric', 'between:20,250'],
            'pain_score' => ['nullable', 'integer', 'between:0,10'],
            'blood_glucose_mmol' => ['nullable', 'numeric', 'between:0.5,40'],
            'muac_cm' => ['nullable', 'numeric', 'between:5,50'],
            'consciousness' => ['nullable', Rule::enum(Consciousness::class)],
            'notes' => ['nullable', 'string', 'max:2000'],
            'chief_complaint' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'temperature_c.between' => 'Temperature must be between 30 and 45 °C. Check for a typo.',
            'diastolic_bp.lt' => 'Diastolic pressure must be lower than systolic.',
        ];
    }
}
