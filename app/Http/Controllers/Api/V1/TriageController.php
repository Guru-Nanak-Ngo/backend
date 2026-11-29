<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Triage\CompleteTriage;
use App\Actions\Triage\RecordVitals;
use App\Enums\AppointmentStatus;
use App\Enums\LabOrderStatus;
use App\Enums\TriagePriority;
use App\Enums\TriageStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\RecordVitalsRequest;
use App\Http\Resources\AppointmentResource;
use App\Http\Resources\VisitResource;
use App\Http\Resources\VitalSignResource;
use App\Http\Responses\ApiResponse;
use App\Models\Appointment;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\Visit;
use App\Models\VitalSign;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Nurse station: triage queue, vitals and priority; doctor queue ordered by priority.
 */
class TriageController extends Controller
{
    public const VISIT_RELATIONS = [...VisitController::RELATIONS, 'latestVitals.recorder', 'triagedBy'];

    /**
     * Patients in the hospital who still need triage, oldest arrival first.
     */
    public function queue(Request $request): JsonResponse
    {
        Gate::authorize('triage.view');
        $data = $request->validate(['department' => ['nullable', 'string']]);

        $visits = Visit::query()
            ->with(self::VISIT_RELATIONS)
            ->active()
            ->where('triage_status', TriageStatus::Pending)
            ->when($data['department'] ?? null, fn ($query, $slug) => $query->whereRelation('department', 'slug', $slug))
            ->orderBy('opened_at')
            ->get();

        return ApiResponse::success(VisitResource::collection($visits), meta: ['count' => $visits->count()]);
    }

    public function record(RecordVitalsRequest $request, Visit $visit, RecordVitals $record): JsonResponse
    {
        Gate::authorize('vitals.record');

        $vitals = $record->handle(
            $visit,
            $request->safe()->only(VitalSign::MEASUREMENTS),
            $request->user(),
            $request->input('notes'),
            $request->input('chief_complaint'),
        );

        $message = $vitals->flags === []
            ? 'Vitals recorded.'
            : 'Vitals recorded. '.count($vitals->flags).' abnormal value(s) flagged.';

        return ApiResponse::created(new VitalSignResource($vitals->load('recorder')), $message);
    }

    public function index(Visit $visit): JsonResponse
    {
        Gate::authorize('vitals.view');

        return ApiResponse::success(VitalSignResource::collection($visit->vitals()->with('recorder')->get()));
    }

    public function forPatient(Patient $patient): JsonResponse
    {
        Gate::authorize('vitals.view');

        return ApiResponse::success(VitalSignResource::collection(
            VitalSign::query()->with('recorder')->where('patient_id', $patient->id)->latest('recorded_at')->limit(50)->get()
        ));
    }

    public function complete(Request $request, Visit $visit, CompleteTriage $complete): JsonResponse
    {
        Gate::authorize('triage.perform');
        $data = $request->validate([
            'priority' => ['required', Rule::enum(TriagePriority::class)],
            'override_reason' => ['nullable', 'string', 'max:500'],
            'chief_complaint' => ['nullable', 'string', 'max:500'],
        ]);

        $visit = $complete->handle($visit, TriagePriority::from($data['priority']), $request->user(), $data['override_reason'] ?? null, $data['chief_complaint'] ?? null);

        return ApiResponse::success(new VisitResource($visit->load(self::VISIT_RELATIONS)), 'Triage completed. The patient is now in the doctor\'s queue.');
    }

    /**
     * Checked-in patients for the day: triaged ones by priority then arrival, then those awaiting triage.
     */
    public function doctorQueue(Request $request): JsonResponse
    {
        Gate::authorize('appointments.view');
        $data = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'practitioner' => ['nullable', 'string'],
            'mine' => ['nullable', 'boolean'],
        ]);

        $appointments = Appointment::query()
            ->with([...AppointmentController::RELATIONS, 'patient.visits' => fn ($query) => $query->active()->with('latestVitals')])
            ->whereDate('start_at', $data['date'] ?? now()->toDateString())
            ->whereIn('status', [AppointmentStatus::CheckedIn, AppointmentStatus::InProgress])
            ->when($data['practitioner'] ?? null, fn ($query, $ulid) => $query->whereRelation('practitioner', 'ulid', $ulid))
            ->when($request->boolean('mine'), fn ($query) => $query->where('practitioner_id', $request->user()->practitioner?->id ?? 0))
            ->get();

        $labOrders = LabOrder::query()
            ->with('items:id,lab_order_id,has_critical')
            ->whereIn('visit_id', $appointments->map(fn (Appointment $appointment) => $appointment->patient->visits->first()?->id)->filter())
            ->where('status', '!=', LabOrderStatus::Cancelled)
            ->get(['id', 'visit_id', 'status', 'completed_at'])
            ->groupBy('visit_id');

        $lab = function (Appointment $appointment) use ($labOrders): ?array {
            $orders = $labOrders->get($appointment->patient->visits->first()?->id);

            if ($orders === null) {
                return null;
            }

            $completed = $orders->where('status', LabOrderStatus::Completed);

            return [
                'open' => $orders->count() - $completed->count(),
                'ready' => $completed->count(),
                'results_ready' => $completed->isNotEmpty() && $completed->count() === $orders->count(),
                'critical' => $completed->contains(fn (LabOrder $order) => $order->items->contains('has_critical', true)),
                'latest_completed_at' => $completed->max('completed_at')?->toIso8601String(),
            ];
        };

        $entry = function (Appointment $appointment) use ($request, $lab): array {
            $visit = $appointment->patient->visits->first();

            return [
                'appointment' => (new AppointmentResource($appointment))->resolve($request),
                'triage' => $visit ? self::triageSummary($visit) : null,
                'lab' => $lab($appointment),
            ];
        };

        [$triaged, $waiting] = $appointments->partition(fn (Appointment $appointment) => $appointment->patient->visits->first()?->isTriaged());

        /** @var Collection<int, Appointment> $triaged */
        $triaged = $triaged->sortBy(fn (Appointment $appointment) => [
            $appointment->status === AppointmentStatus::InProgress ? 0 : 1,
            ($lab($appointment)['results_ready'] ?? false) ? 0 : 1,
            $appointment->patient->visits->first()->triage_priority?->rank() ?? 9,
            $appointment->checked_in_at?->getTimestamp() ?? 0,
        ]);

        return ApiResponse::success([
            'queue' => $triaged->values()->map($entry),
            'awaiting_triage' => $waiting->sortBy('checked_in_at')->values()->map($entry),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function triageSummary(Visit $visit): array
    {
        $latest = $visit->relationLoaded('latestVitals') ? $visit->latestVitals : null;

        return [
            'status' => $visit->triage_status->value,
            'priority' => $visit->triage_priority?->value,
            'suggested_priority' => $visit->suggested_priority?->value,
            'override_reason' => $visit->triage_override_reason,
            'chief_complaint' => $visit->chief_complaint,
            'triaged_at' => $visit->triaged_at?->toIso8601String(),
            'early_warning_score' => $latest?->early_warning_score,
            'warning_level' => $latest?->warning_level?->value,
            'flags' => $latest?->flags ?? [],
            'latest_vitals_at' => $latest?->recorded_at->toIso8601String(),
        ];
    }
}
