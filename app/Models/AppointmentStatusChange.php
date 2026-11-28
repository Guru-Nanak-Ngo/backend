<?php

namespace App\Models;

use App\Enums\ActorType;
use App\Enums\AppointmentEvent;
use App\Enums\AppointmentStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry of an appointment's timeline.
 */
#[Fillable(['appointment_id', 'event', 'from_status', 'to_status', 'actor_id', 'actor_type', 'reason', 'meta'])]
class AppointmentStatusChange extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id')->withTrashed();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'event' => AppointmentEvent::class,
            'from_status' => AppointmentStatus::class,
            'to_status' => AppointmentStatus::class,
            'actor_type' => ActorType::class,
            'meta' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }
}
