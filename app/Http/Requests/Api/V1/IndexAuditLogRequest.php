<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\AuditEvent;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexAuditLogRequest extends FormRequest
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
            'user_id' => ['nullable', 'string', 'ulid'],
            'event' => ['nullable', 'array'],
            'event.*' => [Rule::enum(AuditEvent::class)],
            'subject_type' => ['nullable', 'string', Rule::in(array_keys(Relation::morphMap()))],
            'subject_id' => ['nullable', 'string', 'max:40', 'required_with:subject_type'],
            'tag' => ['nullable', 'string', 'max:40'],
            'request_id' => ['nullable', 'string', 'max:64'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    /**
     * Accept `event=login` as well as `event[]=login&event[]=logout`.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('event'))) {
            $this->merge(['event' => explode(',', $this->input('event'))]);
        }
    }
}
