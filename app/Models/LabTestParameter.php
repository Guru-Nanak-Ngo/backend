<?php

namespace App\Models;

use App\Enums\ResultFlag;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * value_type: numeric (ranges), choice (from `choices`, abnormal ones in `abnormal_choices`), text.
 */
#[Fillable(['lab_test_id', 'code', 'name', 'value_type', 'unit', 'reference_low', 'reference_high', 'critical_low', 'critical_high', 'choices', 'abnormal_choices', 'sort_order'])]
class LabTestParameter extends Model
{
    /**
     * @return BelongsTo<LabTest, $this>
     */
    public function test(): BelongsTo
    {
        return $this->belongsTo(LabTest::class, 'lab_test_id');
    }

    public function referenceRange(): ?string
    {
        if ($this->value_type !== 'numeric' || ($this->reference_low === null && $this->reference_high === null)) {
            return $this->value_type === 'choice' && $this->abnormal_choices ? 'Normal: '.implode(', ', array_diff($this->choices ?? [], $this->abnormal_choices)) : null;
        }

        $format = fn (?float $value) => $value === null ? null : rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');

        return match (true) {
            $this->reference_low !== null && $this->reference_high !== null => $format($this->reference_low).'–'.$format($this->reference_high),
            $this->reference_low !== null => '≥ '.$format($this->reference_low),
            default => '≤ '.$format($this->reference_high),
        };
    }

    public function flag(string $value): ResultFlag
    {
        if ($this->value_type === 'choice') {
            return in_array($value, $this->abnormal_choices ?? [], true) ? ResultFlag::Abnormal : ResultFlag::Normal;
        }

        if ($this->value_type !== 'numeric' || ! is_numeric($value)) {
            return ResultFlag::Normal;
        }

        $number = (float) $value;

        return match (true) {
            $this->critical_low !== null && $number <= $this->critical_low => ResultFlag::CriticalLow,
            $this->critical_high !== null && $number >= $this->critical_high => ResultFlag::CriticalHigh,
            $this->reference_low !== null && $number < $this->reference_low => ResultFlag::Low,
            $this->reference_high !== null && $number > $this->reference_high => ResultFlag::High,
            default => ResultFlag::Normal,
        };
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'reference_low' => 'float', 'reference_high' => 'float', 'critical_low' => 'float', 'critical_high' => 'float',
            'choices' => 'array', 'abnormal_choices' => 'array',
        ];
    }
}
