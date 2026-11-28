<?php

namespace App\Models;

use App\Enums\TagStatus;
use Database\Factories\PatientTagFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A reusable identification tag. `code` (GNH-TAG-000123) is the QR payload and
 * never contains patient data; `rfid_uid` is the optional chip UID.
 */
#[Fillable(['rfid_uid', 'label', 'status', 'current_assignment_id', 'registered_by', 'lost_at'])]
#[Hidden(['id', 'current_assignment_id', 'registered_by'])]
class PatientTag extends Model
{
    /** @use HasFactory<PatientTagFactory> */
    use HasFactory, HasUlids;

    public const CODE_PREFIX = 'GNH-TAG-';

    protected static function booted(): void
    {
        static::created(function (PatientTag $tag): void {
            $tag->code = self::CODE_PREFIX.str_pad((string) $tag->id, 6, '0', STR_PAD_LEFT);
            $tag->saveQuietly();
        });
    }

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
     * @return BelongsTo<TagAssignment, $this>
     */
    public function currentAssignment(): BelongsTo
    {
        return $this->belongsTo(TagAssignment::class, 'current_assignment_id');
    }

    /**
     * @return HasMany<TagAssignment, $this>
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(TagAssignment::class);
    }

    public function isPairable(): bool
    {
        return in_array($this->status, [TagStatus::Available, TagStatus::Assigned], true);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => TagStatus::class,
            'lost_at' => 'immutable_datetime',
        ];
    }
}
