<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['consultation_id', 'sequence', 'source', 'text', 'duration_ms', 'confidence', 'received_at'])]
class ConsultationSegment extends Model
{
    public $timestamps = false;

    /**
     * @return BelongsTo<Consultation, $this>
     */
    public function consultation(): BelongsTo
    {
        return $this->belongsTo(Consultation::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sequence' => 'integer',
            'duration_ms' => 'integer',
            'confidence' => 'float',
            'received_at' => 'immutable_datetime',
        ];
    }
}
