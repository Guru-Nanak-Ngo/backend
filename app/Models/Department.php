<?php

namespace App\Models;

use App\Concerns\Auditable;
use Database\Factories\DepartmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'slug', 'description', 'is_active', 'is_public', 'default_slot_minutes', 'sort_order'])]
#[Hidden(['id'])]
class Department extends Model
{
    /** @use HasFactory<DepartmentFactory> */
    use Auditable, HasFactory;

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * @return HasMany<Practitioner, $this>
     */
    public function practitioners(): HasMany
    {
        return $this->hasMany(Practitioner::class);
    }

    /**
     * @param  Builder<Department>  $query
     */
    public function scopeBookableOnline(Builder $query): void
    {
        $query->where('is_active', true)->where('is_public', true);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_public' => 'boolean',
            'default_slot_minutes' => 'integer',
            'sort_order' => 'integer',
        ];
    }
}
