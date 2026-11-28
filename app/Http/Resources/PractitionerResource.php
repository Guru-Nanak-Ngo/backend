<?php

namespace App\Http\Resources;

use App\Models\Practitioner;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Practitioner
 */
class PractitionerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'name' => $this->displayName(),
            'title' => $this->title,
            'specialty' => $this->specialty,
            'bio' => $this->bio,
            'accepts_online_booking' => $this->accepts_online_booking,
            'is_active' => $this->is_active,
            'user' => $this->whenLoaded('user', fn () => [
                'id' => $this->user->ulid,
                'name' => $this->user->name,
                'email' => $this->user->email,
            ]),
            'department' => $this->whenLoaded('department', fn () => [
                'slug' => $this->department->slug,
                'name' => $this->department->name,
            ]),
            'schedules' => ScheduleResource::collection($this->whenLoaded('schedules')),
        ];
    }
}
