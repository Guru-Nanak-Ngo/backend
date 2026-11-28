<?php

namespace App\Http\Resources;

use App\Models\AppointmentFee;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AppointmentFee
 */
class AppointmentFeeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'label' => $this->label,
            'department' => $this->department ? ['slug' => $this->department->slug, 'name' => $this->department->name] : null,
            'practitioner' => $this->practitioner ? ['id' => $this->practitioner->ulid, 'name' => $this->practitioner->displayName()] : null,
            'visit_type' => $this->visit_type?->value,
            'amount' => (float) $this->amount,
            'is_active' => $this->is_active,
            'specificity' => $this->specificity(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
