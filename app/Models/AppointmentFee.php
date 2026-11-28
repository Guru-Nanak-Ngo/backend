<?php

namespace App\Models;

use App\Concerns\Auditable;
use App\Enums\VisitType;
use Database\Factories\AppointmentFeeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A price rule. Empty department / practitioner / visit type means "any".
 */
#[Fillable(['label', 'department_id', 'practitioner_id', 'visit_type', 'amount', 'is_active'])]
#[Hidden(['id', 'department_id', 'practitioner_id'])]
class AppointmentFee extends Model
{
    /** @use HasFactory<AppointmentFeeFactory> */
    use Auditable, HasFactory, HasUlids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /**
     * @return BelongsTo<Department, $this>
     */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * @return BelongsTo<Practitioner, $this>
     */
    public function practitioner(): BelongsTo
    {
        return $this->belongsTo(Practitioner::class);
    }

    /**
     * Higher = more specific: practitioner (4) > department (2) > visit type (1).
     */
    public function specificity(): int
    {
        return ($this->practitioner_id ? 4 : 0) + ($this->department_id ? 2 : 0) + ($this->visit_type ? 1 : 0);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'visit_type' => VisitType::class,
            'amount' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }
}
