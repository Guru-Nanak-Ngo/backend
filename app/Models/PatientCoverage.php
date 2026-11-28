<?php

namespace App\Models;

use App\Enums\CoverageStatus;
use Database\Factories\PatientCoverageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A patient's health cover, e.g. their SHA membership.
 */
#[Fillable(['patient_id', 'provider', 'member_number', 'status', 'scheme', 'member_type', 'source', 'verified_at', 'verified_by', 'payload'])]
#[Hidden(['id', 'patient_id', 'verified_by', 'payload'])]
class PatientCoverage extends Model
{
    /** @use HasFactory<PatientCoverageFactory> */
    use HasFactory, HasUlids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    /**
     * @return BelongsTo<Patient, $this>
     */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CoverageStatus::class,
            'verified_at' => 'immutable_datetime',
            'payload' => 'array',
        ];
    }
}
