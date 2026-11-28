<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Typed access to admin settings (schema in config/settings.php).
 *
 *   $settings->get('billing.appointment_fees_enabled');   // false
 *   $settings->set('billing', ['appointment_fees_enabled' => true]);
 */
class Settings
{
    private const CACHE_KEY = 'settings.values';

    /**
     * @return array<string, array<string, mixed>>
     */
    public function schema(): array
    {
        return config('settings', []);
    }

    /**
     * @return array<string, mixed>
     */
    public function groupSchema(string $group): array
    {
        return $this->schema()[$group] ?? throw new InvalidArgumentException("Unknown settings group [{$group}].");
    }

    /**
     * @return array<string, mixed>
     */
    public function keySchema(string $group, string $key): array
    {
        return $this->groupSchema($group)['keys'][$key] ?? throw new InvalidArgumentException("Unknown setting [{$group}.{$key}].");
    }

    public function hasGroup(string $group): bool
    {
        return array_key_exists($group, $this->schema());
    }

    public function get(string $path): mixed
    {
        [$group, $key] = explode('.', $path, 2);
        $definition = $this->keySchema($group, $key);
        $stored = $this->stored();

        if (! array_key_exists("{$group}.{$key}", $stored)) {
            return $this->cast($definition, $definition['default'] ?? null);
        }

        ['value' => $raw, 'encrypted' => $encrypted] = $stored["{$group}.{$key}"];

        if ($raw === null) {
            return null;
        }

        return $this->cast($definition, json_decode($encrypted ? Crypt::decryptString($raw) : $raw, true));
    }

    /**
     * Every value of a group (secrets decrypted). For internal use only.
     *
     * @return array<string, mixed>
     */
    public function group(string $group): array
    {
        $values = [];
        foreach (array_keys($this->groupSchema($group)['keys']) as $key) {
            $values[$key] = $this->get("{$group}.{$key}");
        }

        return $values;
    }

    /**
     * Persist values of one group. Returns the keys whose value actually changed.
     *
     * @param  array<string, mixed>  $values
     * @return list<string>
     */
    public function set(string $group, array $values, ?int $userId = null): array
    {
        $changed = [];

        DB::transaction(function () use ($group, $values, $userId, &$changed): void {
            foreach ($values as $key => $value) {
                $definition = $this->keySchema($group, $key);
                $value = $value === null ? null : $this->cast($definition, $value);

                if ($this->get("{$group}.{$key}") === $value) {
                    continue;
                }

                $isSecret = (bool) ($definition['secret'] ?? false);
                $encoded = $value === null ? null : json_encode($value);

                Setting::query()->updateOrCreate(
                    ['group' => $group, 'key' => $key],
                    [
                        'value' => $isSecret && $encoded !== null ? Crypt::encryptString($encoded) : $encoded,
                        'is_encrypted' => $isSecret,
                        'updated_by' => $userId,
                    ],
                );

                $changed[] = $key;
            }
        });

        $this->flush();

        return $changed;
    }

    /**
     * API representation of a group: secrets masked, computed values added.
     *
     * @return array<string, mixed>
     */
    public function present(string $group): array
    {
        $presented = [];

        foreach ($this->groupSchema($group)['keys'] as $key => $definition) {
            $value = $this->get("{$group}.{$key}");

            $presented[$key] = ($definition['secret'] ?? false)
                ? ['has_value' => filled($value), 'preview' => filled($value) ? '••••'.Str::substr((string) $value, -4) : null]
                : $value;
        }

        if ($group === 'mpesa') {
            unset($presented['callback_token']);
            $presented['callback_url'] = $this->mpesaCallbackUrl();
        }

        return $presented;
    }

    /**
     * Field metadata so clients can render the settings form.
     *
     * @return array<string, array<string, mixed>>
     */
    public function presentSchema(string $group): array
    {
        return collect($this->groupSchema($group)['keys'])
            ->reject(fn (array $definition) => $definition['readonly'] ?? false)
            ->map(fn (array $definition) => array_filter([
                'type' => $definition['type'],
                'label' => $definition['label'] ?? null,
                'description' => $definition['description'] ?? null,
                'options' => $definition['options'] ?? null,
                'min' => $definition['min'] ?? null,
                'max' => $definition['max'] ?? null,
                'secret' => $definition['secret'] ?? false,
                'default' => ($definition['secret'] ?? false) ? null : ($definition['default'] ?? null),
            ], fn ($item) => $item !== null))
            ->all();
    }

    /**
     * The unguessable token in the M-Pesa callback URL (generated on first use).
     */
    public function mpesaCallbackToken(): string
    {
        $token = $this->get('mpesa.callback_token');

        if (blank($token)) {
            $token = $this->rotateMpesaCallbackToken();
        }

        return $token;
    }

    public function rotateMpesaCallbackToken(?int $userId = null): string
    {
        $token = Str::random(48);
        $this->set('mpesa', ['callback_token' => $token], $userId);

        return $token;
    }

    public function mpesaCallbackUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/api/v1/payments/mpesa/callback/'.$this->mpesaCallbackToken();
    }

    public function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Stored rows keyed "group.key". Secrets stay encrypted in the cache and
     * are only decrypted in get().
     *
     * @return array<string, array{value: ?string, encrypted: bool}>
     */
    private function stored(): array
    {
        return Cache::rememberForever(self::CACHE_KEY, fn (): array => Setting::query()->get()
            ->mapWithKeys(fn (Setting $setting): array => ["{$setting->group}.{$setting->key}" => [
                'value' => $setting->value,
                'encrypted' => $setting->is_encrypted,
            ]])
            ->all());
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function cast(array $definition, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($definition['type']) {
            'bool' => filter_var($value, FILTER_VALIDATE_BOOL),
            'int' => (int) $value,
            'decimal' => round((float) $value, 2),
            default => (string) $value,
        };
    }
}
