<?php

namespace App\Http\Resources;

use App\Models\PractitionerSchedule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * @mixin PractitionerSchedule
 */
class ScheduleResource extends JsonResource
{
    public const DAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'day_of_week' => $this->day_of_week,
            'day_name' => self::DAYS[$this->day_of_week],
            'start_time' => Carbon::parse($this->start_time)->format('H:i'),
            'end_time' => Carbon::parse($this->end_time)->format('H:i'),
            'slot_minutes' => $this->slot_minutes,
            'capacity_per_slot' => $this->capacity_per_slot,
            'effective_from' => $this->effective_from?->toDateString(),
            'effective_until' => $this->effective_until?->toDateString(),
            'is_active' => $this->is_active,
        ];
    }
}
