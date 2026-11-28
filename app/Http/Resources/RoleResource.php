<?php

namespace App\Http\Resources;

use App\Services\RbacMatrix;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Spatie\Permission\Models\Role;

/**
 * @mixin Role
 */
class RoleResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $matrix = app(RbacMatrix::class);
        $definition = $matrix->roles()[$this->name] ?? null;

        return [
            'name' => $this->name,
            'label' => $definition['label'] ?? $this->name,
            'description' => $definition['description'] ?? null,
            'is_system' => $definition !== null,
            'users_count' => $this->whenHas('users_count'),
            'permissions' => $this->whenLoaded('permissions', fn () => $this->permissions->pluck('name')->sort()->values()),
        ];
    }
}
