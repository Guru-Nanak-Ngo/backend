<?php

namespace App\Models;

use App\Concerns\Auditable;
use Database\Factories\PractitionerScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A weekly working window, e.g. Monday 08:00–13:00 in 30 minute slots.
 * day_of_week: 0 = Sunday ... 6 = Saturday (Carbon dayOfWeek).
 */
#[Fillable(['practitioner_id', 'day_of_week', 'start_time', 'end_time', 'slot_minutes', 'capacity_per_slot', 'effective_from', 'effective_until', 'is_active'])]
#[Hidden(['id', 'practitioner_id'])]
class PractitionerSchedule extends Model
{
    /** @use HasFactory<PractitionerScheduleFactory> */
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

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'day_of_week' => 'integer',
            'slot_minutes' => 'integer',
            'capacity_per_slot' => 'integer',
            'effective_from' => 'date:Y-m-d',
            'effective_until' => 'date:Y-m-d',
            'is_active' => 'boolean',
        ];
    }
}
