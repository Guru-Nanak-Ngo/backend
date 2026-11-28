<?php

namespace App\Models;

use App\Concerns\Auditable;
use App\Enums\ScheduleExceptionType;
use Database\Factories\ScheduleExceptionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A one-off change to availability. practitioner_id null = applies to the whole hospital
 * (public holiday). start/end null = the whole day.
 */
#[Fillable(['practitioner_id', 'date', 'start_time', 'end_time', 'type', 'reason', 'created_by'])]
#[Hidden(['id', 'practitioner_id', 'created_by'])]
class ScheduleException extends Model
{
    /** @use HasFactory<ScheduleExceptionFactory> */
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
     * @return BelongsTo<Practitioner, $this>
     */
    public function practitioner(): BelongsTo
    {
        return $this->belongsTo(Practitioner::class);
    }

    public function isAllDay(): bool
    {
        return $this->start_time === null || $this->end_time === null;
    }

    public function isHospitalWide(): bool
    {
        return $this->practitioner_id === null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
            'type' => ScheduleExceptionType::class,
        ];
    }
}
