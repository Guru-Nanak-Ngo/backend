<?php

namespace App\Models;

use App\Enums\LabItemStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['lab_order_id', 'lab_test_id', 'status', 'specimen_label', 'resulted_at', 'resulted_by', 'result_notes', 'has_abnormal', 'has_critical'])]
#[Hidden(['id', 'lab_order_id', 'lab_test_id', 'resulted_by'])]
class LabOrderItem extends Model
{
    use HasUlids;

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
     * @return BelongsTo<LabOrder, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(LabOrder::class, 'lab_order_id');
    }

    /**
     * @return BelongsTo<LabTest, $this>
     */
    public function test(): BelongsTo
    {
        return $this->belongsTo(LabTest::class, 'lab_test_id');
    }

    /**
     * @return HasMany<LabResult, $this>
     */
    public function results(): HasMany
    {
        return $this->hasMany(LabResult::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function resultedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resulted_by')->withTrashed();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => LabItemStatus::class,
            'resulted_at' => 'immutable_datetime',
            'has_abnormal' => 'boolean',
            'has_critical' => 'boolean',
        ];
    }
}
