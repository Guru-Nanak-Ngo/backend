<?php

namespace App\Http\Resources;

use App\Enums\LabItemStatus;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin LabOrder
 */
class LabOrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();

        return [
            'id' => $this->ulid,
            'order_no' => $this->order_no,
            'status' => $this->status->value,
            'priority' => $this->priority->value,
            'clinical_notes' => $this->clinical_notes,
            'patient' => $this->whenLoaded('patient', fn () => [
                'id' => $this->patient->ulid,
                'patient_no' => $this->patient->patient_no,
                'full_name' => $this->patient->fullName(),
                'gender' => $this->patient->gender?->value,
                'age' => $this->patient->date_of_birth?->age,
            ]),
            'visit' => $this->whenLoaded('visit', fn () => $this->visit ? ['id' => $this->visit->ulid, 'visit_no' => $this->visit->visit_no, 'location' => $this->visit->location] : null),
            'ordered_by' => $this->whenLoaded('orderedBy', fn () => $this->orderedBy?->name),
            'ordered_at' => $this->ordered_at->toIso8601String(),
            'collected_at' => $this->collected_at?->toIso8601String(),
            'collected_by' => $this->whenLoaded('collectedBy', fn () => $this->collectedBy?->name),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
            'has_abnormal' => $this->whenLoaded('items', fn () => $this->items->contains('has_abnormal', true)),
            'has_critical' => $this->whenLoaded('items', fn () => $this->items->contains('has_critical', true)),
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn (LabOrderItem $item) => [
                'id' => $item->ulid,
                'test' => ['code' => $item->test->code, 'name' => $item->test->name, 'specimen_type' => $item->test->specimen_type, 'section' => $item->test->section],
                'status' => $item->status->value,
                'specimen_label' => $item->specimen_label,
                'resulted_at' => $item->resulted_at?->toIso8601String(),
                'resulted_by' => $item->resultedBy?->name,
                'result_notes' => $item->result_notes,
                'has_abnormal' => $item->has_abnormal,
                'has_critical' => $item->has_critical,
                'results' => $item->results->map(fn (LabResult $result) => [
                    'parameter' => $result->parameter->code,
                    'name' => $result->parameter->name,
                    'value' => $result->value,
                    'unit' => $result->unit,
                    'reference_range' => $result->reference_range,
                    'flag' => $result->flag->value,
                ])->values(),
            ])->values()),
            'allowed_actions' => $viewer ? array_values(array_filter([
                $this->status->isOpen() && $viewer->can('lab_orders.collect') && $this->items->contains('status', LabItemStatus::Pending) ? 'collect' : null,
                $this->status->isOpen() && $viewer->can('lab_orders.record_results') && $this->items->contains('status', LabItemStatus::Collected) ? 'record_results' : null,
                $this->status->isOpen() && $viewer->can('lab_orders.update') && ! $this->items->contains('status', LabItemStatus::Resulted) ? 'cancel' : null,
            ])) : [],
        ];
    }
}
