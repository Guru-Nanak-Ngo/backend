<?php

namespace App\Models;

use App\Enums\PrescriptionItemStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'prescription_id', 'drug_id', 'drug_name', 'dose', 'dose_units', 'route', 'frequency', 'duration_days', 'quantity',
    'instructions', 'status', 'substituted_drug_id', 'charged_quantity', 'unit_price', 'quantity_dispensed', 'pharmacist_note',
])]
#[Hidden(['id', 'prescription_id', 'drug_id', 'substituted_drug_id'])]
class PrescriptionItem extends Model
{
    use HasUlids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    /**
     * @return BelongsTo<Prescription, $this>
     */
    public function prescription(): BelongsTo
    {
        return $this->belongsTo(Prescription::class);
    }

    /**
     * @return BelongsTo<Drug, $this>
     */
    public function drug(): BelongsTo
    {
        return $this->belongsTo(Drug::class);
    }

    /**
     * @return BelongsTo<Drug, $this>
     */
    public function substitutedDrug(): BelongsTo
    {
        return $this->belongsTo(Drug::class, 'substituted_drug_id');
    }

    /**
     * The drug actually handed over: the substitute when the pharmacist chose one.
     */
    public function dispensingDrug(): ?Drug
    {
        return $this->substitutedDrug ?? $this->drug;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PrescriptionItemStatus::class,
            'dose_units' => 'decimal:2',
            'duration_days' => 'integer',
            'quantity' => 'integer',
            'charged_quantity' => 'integer',
            'quantity_dispensed' => 'integer',
            'unit_price' => 'decimal:2',
        ];
    }
}
