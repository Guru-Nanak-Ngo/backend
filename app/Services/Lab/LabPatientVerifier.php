<?php

namespace App\Services\Lab;

use App\Enums\AuditEvent;
use App\Enums\LabOrderStatus;
use App\Enums\TagStatus;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\PatientTag;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Tags\TagResolver;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Positive patient identification at the lab: the scanned wristband (QR code or RFID)
 * must belong to the patient the lab order was placed for.
 */
class LabPatientVerifier
{
    public function __construct(private TagResolver $resolver, private AuditLogger $audit) {}

    /**
     * @return array{match: ?bool, tag: PatientTag, patient: ?Patient, order: ?LabOrder, open_orders: Collection<int, LabOrder>, alerts: list<array{level: string, message: string}>}
     */
    public function verify(string $value, ?LabOrder $order, User $actor): array
    {
        $tag = $this->resolver->resolve($value) ?? throw new HttpException(404, 'This tag is not registered.');
        $tag->load('currentAssignment.patient');

        $assignment = $tag->currentAssignment?->isActive() ? $tag->currentAssignment : null;
        $patient = $assignment?->patient;
        $alerts = [];

        if ($tag->status === TagStatus::Lost || $tag->status === TagStatus::Retired) {
            $alerts[] = ['level' => 'danger', 'message' => "This tag is marked {$tag->status->value}. Do not use it to identify the patient; confirm identity verbally and replace the wristband."];
            $patient = null;
        } elseif ($patient === null) {
            $alerts[] = ['level' => 'danger', 'message' => 'This wristband is not paired to any patient. Confirm identity verbally before collecting samples.'];
        }

        $match = null;

        if ($order !== null) {
            $order->loadMissing('patient');
            $match = $patient !== null && $patient->id === $order->patient_id;

            if ($patient !== null && ! $match) {
                $alerts[] = ['level' => 'danger', 'message' => "WRONG PATIENT: this wristband belongs to {$patient->fullName()} ({$patient->patient_no}), but {$order->order_no} is for {$order->patient->fullName()} ({$order->patient->patient_no}). Do not collect or report."];
            } elseif ($match && ! $order->status->isOpen()) {
                $alerts[] = ['level' => 'warning', 'message' => "Right patient, but {$order->order_no} is already {$order->status->value}."];
            }
        }

        $openOrders = $patient
            ? LabOrder::query()->with(['items.test'])->where('patient_id', $patient->id)
                ->whereIn('status', [LabOrderStatus::Ordered, LabOrderStatus::SampleCollected, LabOrderStatus::InProgress])
                ->orderByRaw("case priority when 'stat' then 0 when 'urgent' then 1 else 2 end")->orderBy('ordered_at')->get()
            : collect();

        if ($patient !== null && $order === null && $openOrders->isEmpty()) {
            $alerts[] = ['level' => 'warning', 'message' => 'This patient has no open lab orders. Check with the requesting doctor.'];
        }

        $this->audit->log(AuditEvent::LabPatientVerified, $patient ?? $tag, null, array_filter([
            'tag' => $tag->code,
            'order' => $order?->order_no,
            'result' => $match === null ? 'identified' : ($match ? 'match' : 'mismatch'),
        ]), array_values(array_filter(['lab', 'tags', $match === false ? 'security' : null])), $actor);

        return ['match' => $match, 'tag' => $tag, 'patient' => $patient, 'order' => $order, 'open_orders' => $openOrders, 'alerts' => $alerts];
    }
}
