<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Practitioner;
use App\Models\PractitionerSchedule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Create (POST /practitioners/{p}/schedules) or replace (PUT /schedules/{s}) a weekly window.
 */
class StoreScheduleRequest extends FormRequest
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
            'day_of_week' => ['required', 'integer', 'between:0,6'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'slot_minutes' => ['nullable', 'integer', 'min:5', 'max:240'],
            'capacity_per_slot' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'effective_from' => ['nullable', 'date'],
            'effective_until' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Reject windows overlapping another active window of the same practitioner and day.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || $this->boolean('is_active', true) === false) {
                return;
            }

            $current = $this->route('schedule');
            $practitioner = $current instanceof PractitionerSchedule ? $current->practitioner : $this->route('practitioner');

            if (! $practitioner instanceof Practitioner) {
                return;
            }

            $from = $this->input('effective_from');
            $until = $this->input('effective_until');

            $overlap = $practitioner->schedules()
                ->where('is_active', true)
                ->where('day_of_week', $this->integer('day_of_week'))
                ->when($current instanceof PractitionerSchedule, fn ($query) => $query->whereKeyNot($current->id))
                ->where('start_time', '<', $this->input('end_time'))
                ->where('end_time', '>', $this->input('start_time'))
                ->where(fn ($query) => $query->whereNull('effective_until')->when($from, fn ($inner) => $inner->orWhere('effective_until', '>=', $from)))
                ->where(fn ($query) => $query->whereNull('effective_from')->when($until, fn ($inner) => $inner->orWhere('effective_from', '<=', $until)))
                ->exists();

            if ($overlap) {
                $validator->errors()->add('start_time', 'This overlaps another working window on the same day.');
            }
        }];
    }
}
