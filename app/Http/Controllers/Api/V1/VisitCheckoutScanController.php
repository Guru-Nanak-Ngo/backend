<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Visits\CheckOutVisit;
use App\Enums\AuditEvent;
use App\Enums\TagStatus;
use App\Exceptions\AppointmentException;
use App\Http\Controllers\Controller;
use App\Http\Resources\VisitResource;
use App\Http\Responses\ApiResponse;
use App\Models\PatientTag;
use App\Models\TagAssignment;
use App\Services\AuditLogger;
use App\Services\Tags\TagResolver;
use App\Services\Visits\CheckoutReadiness;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Reception: scan the patient's card (QR or RFID) to check them out.
 * confirm=false previews what is still open; confirm=true checks out and unpairs the card(s).
 */
class VisitCheckoutScanController extends Controller
{
    public const DEFAULT_REASON = 'Checked out at reception (card scan)';

    public function __invoke(Request $request, TagResolver $resolver, CheckoutReadiness $readiness, CheckOutVisit $checkOut, AuditLogger $audit): JsonResponse
    {
        abort_unless($request->user()->can('visits.checkout') && $request->user()->can('tags.scan'), 403);
        $data = $request->validate([
            'value' => ['required', 'string', 'max:60'],
            'confirm' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $tag = $resolver->resolve($data['value']) ?? throw new AppointmentException(404, 'This tag is not registered.');

        if ($tag->status === TagStatus::Lost || $tag->status === TagStatus::Retired) {
            throw AppointmentException::rule("This card was reported {$tag->status->value}. Find the patient by name to check them out.");
        }

        $tag->load('currentAssignment.visit.appointment', 'currentAssignment.patient');
        $assignment = $tag->currentAssignment?->isActive() ? $tag->currentAssignment : null;
        $visit = $assignment?->visit;

        if ($visit === null || ! $visit->isActive()) {
            throw AppointmentException::rule('This card is not paired to a patient with an active visit.');
        }

        $patient = $assignment->patient;
        $cards = TagAssignment::query()->active()->where('visit_id', $visit->id)->with('tag')->get()
            ->map(fn (TagAssignment $paired) => $this->card($paired->tag))->values();
        $assessment = $readiness->assess($visit);

        if (! $request->boolean('confirm')) {
            $audit->log(AuditEvent::Viewed, $patient, null, ['via' => 'checkout_scan', 'tag' => $tag->code], ['tags', 'phi', 'visits'], $request->user());

            return ApiResponse::success([
                'patient' => [
                    'id' => $patient->ulid,
                    'patient_no' => $patient->patient_no,
                    'full_name' => $patient->fullName(),
                    'gender' => $patient->gender?->value,
                    'age' => $patient->date_of_birth?->age,
                    'phone' => $patient->phone,
                ],
                'visit' => (new VisitResource($visit->load(VisitController::RELATIONS)))->resolve($request),
                'cards' => $cards,
                ...$assessment,
            ], $assessment['can_checkout'] ? 'Ready to check out.' : 'Cannot check out yet.');
        }

        if (! $assessment['can_checkout']) {
            throw AppointmentException::rule($assessment['blockers'][0]['message']);
        }

        $codes = $cards->pluck('code')->all();
        $closed = $checkOut->handle($visit, $request->user(), $data['reason'] ?? self::DEFAULT_REASON, array_filter([
            'via' => 'card_scan',
            'tag' => $tag->code,
            'warnings' => collect($assessment['warnings'])->pluck('message')->all() ?: null,
        ]));

        $released = PatientTag::query()->whereIn('code', $codes)->get()->map(fn (PatientTag $card) => $this->card($card))->values();
        $label = count($codes) === 1 ? "Card {$codes[0]} is" : 'Cards '.implode(', ', $codes).' are';

        return ApiResponse::success([
            'checked_out' => true,
            'visit' => (new VisitResource($closed->load(VisitController::RELATIONS)))->resolve($request),
            'released_cards' => $released,
            'warnings' => $assessment['warnings'],
        ], "Patient checked out. {$label} free to reuse.");
    }

    /**
     * @return array{code: string, status: string, has_rfid: bool}
     */
    private function card(PatientTag $tag): array
    {
        return ['code' => $tag->code, 'status' => $tag->status->value, 'has_rfid' => $tag->rfid_uid !== null];
    }
}
