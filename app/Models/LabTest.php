<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['code', 'name', 'section', 'specimen_type', 'turnaround_minutes', 'instructions', 'is_active'])]
#[Hidden(['id'])]
class LabTest extends Model
{
    public function getRouteKeyName(): string
    {
        return 'code';
    }

    /**
     * @return HasMany<LabTestParameter, $this>
     */
    public function parameters(): HasMany
    {
        return $this->hasMany(LabTestParameter::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'turnaround_minutes' => 'integer'];
    }
}
