<?php

namespace Database\Factories;

use App\Enums\AuditEvent;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AuditLog>
 */
class AuditLogFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event' => AuditEvent::Updated,
            'auditable_type' => 'user',
            'auditable_id' => (string) Str::ulid(),
            'old_values' => ['name' => fake()->name()],
            'new_values' => ['name' => fake()->name()],
            'ip_address' => fake()->ipv4(),
            'user_agent' => fake()->userAgent(),
            'request_id' => (string) Str::ulid(),
            'method' => 'PUT',
            'url' => fake()->url(),
        ];
    }

    /**
     * Attribute the entry to the given user (snapshotting their name and roles).
     */
    public function by(User $user): static
    {
        return $this->state(fn (array $attributes) => [
            'user_id' => $user->id,
            'user_name' => $user->name,
            'user_roles' => $user->getRoleNames()->values()->all(),
        ]);
    }
}
