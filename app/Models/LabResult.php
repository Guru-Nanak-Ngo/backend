<?php

namespace App\Models;

use App\Enums\ResultFlag;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['lab_order_item_id', 'lab_test_parameter_id', 'value', 'numeric_value', 'unit', 'reference_range', 'flag'])]
class LabResult extends Model
{
    /**
     * @return BelongsTo<LabTestParameter, $this>
     */
    public function parameter(): BelongsTo
    {
        return $this->belongsTo(LabTestParameter::class, 'lab_test_parameter_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['flag' => ResultFlag::class, 'numeric_value' => 'float'];
    }
}
