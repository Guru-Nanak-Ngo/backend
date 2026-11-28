<?php

namespace App\Models;

use App\Enums\TagReleaseReason;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'patient_tag_id', 'patient_id', 'visit_id', 'assigned_by', 'assigned_at',
    'released_by', 'released_at', 'release_reason', 'release_note',
])]
class TagAssignment extends Model
{
    /**
     * @return BelongsTo<PatientTag, $this>
     */
    public function tag(): BelongsTo
    {
        return $this->belongsTo(PatientTag::class, 'patient_tag_id');
    }

    /**
     * @return BelongsTo<Patient, $this>
     */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Visit, $this>
     */
    public function visit(): BelongsTo
    {
        return $this->belongsTo(Visit::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by')->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function releasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by')->withTrashed();
    }

    public function isActive(): bool
    {
        return $this->released_at === null;
    }

    /**
     * @param  Builder<TagAssignment>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('released_at');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'assigned_at' => 'immutable_datetime',
            'released_at' => 'immutable_datetime',
            'release_reason' => TagReleaseReason::class,
        ];
    }
}
