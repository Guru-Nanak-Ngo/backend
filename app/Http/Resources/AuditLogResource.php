<?php

namespace App\Http\Resources;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AuditLog
 */
class AuditLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->ulid,
            'event' => $this->event->value,
            'actor' => $this->user_id === null ? null : [
                'id' => $this->user?->ulid,
                'name' => $this->user_name,
                'roles' => $this->user_roles ?? [],
            ],
            'subject' => $this->auditable_type === null ? null : [
                'type' => $this->auditable_type,
                'id' => $this->auditable_id,
            ],
            'old_values' => $this->old_values,
            'new_values' => $this->new_values,
            'tags' => $this->tags ?? [],
            'ip_address' => $this->ip_address,
            'user_agent' => $this->user_agent,
            'request_id' => $this->request_id,
            'method' => $this->method,
            'url' => $this->url,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
