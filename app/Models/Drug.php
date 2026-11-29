<?php

namespace App\Models;

use App\Concerns\Auditable;
use Database\Factories\DrugFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['code', 'name', 'generic_name', 'form', 'strength', 'unit', 'unit_price', 'stock_quantity', 'reorder_level', 'is_active'])]
#[Hidden(['id'])]
class Drug extends Model
{
    /** @use HasFactory<DrugFactory> */
    use Auditable, HasFactory;

    public function getRouteKeyName(): string
    {
        return 'code';
    }

    /**
     * @return HasMany<DrugStockMovement, $this>
     */
    public function movements(): HasMany
    {
        return $this->hasMany(DrugStockMovement::class)->orderBy('id');
    }

    /**
     * "Amoxicillin 500mg capsule".
     */
    public function displayName(): string
    {
        return trim("{$this->name} {$this->strength} {$this->form}");
    }

    public function isLowStock(): bool
    {
        return $this->stock_quantity <= $this->reorder_level;
    }

    /**
     * @param  Builder<Drug>  $query
     */
    public function scopeLowStock(Builder $query): void
    {
        $query->whereColumn('stock_quantity', '<=', 'reorder_level');
    }

    /**
     * @param  Builder<Drug>  $query
     */
    public function scopeSearch(Builder $query, string $term): void
    {
        $query->where(fn (Builder $inner) => $inner
            ->where('name', 'like', "%{$term}%")
            ->orWhere('generic_name', 'like', "%{$term}%")
            ->orWhere('code', strtoupper($term)));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['unit_price' => 'decimal:2', 'stock_quantity' => 'integer', 'reorder_level' => 'integer', 'is_active' => 'boolean'];
    }
}
