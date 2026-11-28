<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\VisitType;
use App\Models\AppointmentFee;
use App\Models\Department;
use App\Models\Practitioner;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create (POST) or replace (PUT) a pricing rule.
 */
class StoreAppointmentFeeRequest extends FormRequest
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
            'label' => ['required', 'string', 'max:100'],
            'department' => ['nullable', 'string', Rule::exists('departments', 'slug')],
            'practitioner' => ['nullable', 'string', Rule::exists('practitioners', 'ulid')],
            'visit_type' => ['nullable', Rule::enum(VisitType::class)],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:1000000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * One active rule per combination, and a practitioner must belong to the chosen department.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $attributes = $this->ruleAttributes();
            $practitioner = $attributes['practitioner_id'] ? Practitioner::query()->find($attributes['practitioner_id']) : null;

            if ($practitioner && $attributes['department_id'] && $practitioner->department_id !== $attributes['department_id']) {
                $validator->errors()->add('practitioner', 'The practitioner does not work in this department.');
            }

            if (! $this->boolean('is_active', true)) {
                return;
            }

            $current = $this->route('appointment_fee');

            $duplicate = AppointmentFee::query()
                ->where('is_active', true)
                ->where('department_id', $attributes['department_id'])
                ->where('practitioner_id', $attributes['practitioner_id'])
                ->where('visit_type', $attributes['visit_type'])
                ->when($current instanceof AppointmentFee, fn ($query) => $query->whereKeyNot($current->id))
                ->exists();

            if ($duplicate) {
                $validator->errors()->add('amount', 'An active price already exists for this combination. Edit that rule instead.');
            }
        }];
    }

    /**
     * @return array{label: string, department_id: ?int, practitioner_id: ?int, visit_type: ?string, amount: mixed, is_active: bool}
     */
    public function ruleAttributes(): array
    {
        return [
            'label' => (string) $this->input('label'),
            'department_id' => $this->filled('department') ? Department::query()->where('slug', $this->input('department'))->value('id') : null,
            'practitioner_id' => $this->filled('practitioner') ? Practitioner::query()->where('ulid', $this->input('practitioner'))->value('id') : null,
            'visit_type' => $this->input('visit_type') ?: null,
            'amount' => $this->input('amount'),
            'is_active' => $this->boolean('is_active', true),
        ];
    }
}
