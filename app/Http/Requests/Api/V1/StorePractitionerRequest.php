<?php

namespace App\Http\Requests\Api\V1;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StorePractitionerRequest extends FormRequest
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
            'user_id' => ['required', 'string', Rule::exists('users', 'ulid')->whereNull('deleted_at')],
            'department' => ['required', 'string', Rule::exists('departments', 'slug')],
            'title' => ['nullable', 'string', 'max:20'],
            'specialty' => ['nullable', 'string', 'max:100'],
            'bio' => ['nullable', 'string', 'max:2000'],
            'accepts_online_booking' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $user = User::query()->where('ulid', $this->input('user_id'))->first();

            if ($user === null) {
                return;
            }

            if ($user->hasRole('patient') && $user->getRoleNames()->count() === 1) {
                $validator->errors()->add('user_id', 'Only staff accounts can be practitioners.');
            }

            if ($user->practitioner()->exists()) {
                $validator->errors()->add('user_id', 'This user already has a practitioner profile.');
            }
        }];
    }
}
