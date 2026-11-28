<?php

namespace App\Http\Requests\Api\V1;

use App\Services\Settings;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Rules are generated from config/settings.php for the group in the URL.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = [];

        foreach ($this->definitions() as $key => $definition) {
            if ($definition['readonly'] ?? false) {
                continue;
            }

            $rules[$key] = ['sometimes', ...$this->rulesFor($definition)];
        }

        return $rules;
    }

    /**
     * Unknown and read-only keys are rejected instead of silently ignored.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $definitions = $this->definitions();

            foreach (array_keys($this->all()) as $key) {
                if (! array_key_exists($key, $definitions)) {
                    $validator->errors()->add($key, 'This setting does not exist.');
                } elseif ($definitions[$key]['readonly'] ?? false) {
                    $validator->errors()->add($key, 'This setting is read-only.');
                }
            }
        }];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function definitions(): array
    {
        $settings = app(Settings::class);
        $group = (string) $this->route('group');

        return $settings->hasGroup($group) ? $settings->groupSchema($group)['keys'] : [];
    }

    /**
     * @param  array<string, mixed>  $definition
     * @return list<mixed>
     */
    private function rulesFor(array $definition): array
    {
        $nullable = ($definition['default'] ?? null) === null ? ['nullable'] : ['required'];

        $typeRules = match ($definition['type']) {
            'bool' => ['boolean'],
            'int' => ['integer'],
            'decimal' => ['numeric', 'decimal:0,2'],
            'enum' => [Rule::in(array_keys($definition['options'] ?? []))],
            'email' => ['string', 'email', 'max:255'],
            'url' => ['string', 'url', 'max:255'],
            default => ['string'],
        };

        $bounds = [];
        if (isset($definition['min'])) {
            $bounds[] = 'min:'.$definition['min'];
        }
        if (isset($definition['max'])) {
            $bounds[] = 'max:'.$definition['max'];
        }

        return [...$nullable, ...$typeRules, ...$bounds];
    }
}
