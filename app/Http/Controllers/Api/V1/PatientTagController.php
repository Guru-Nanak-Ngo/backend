<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Visits\OpenVisit;
use App\Enums\AppointmentStatus;
use App\Enums\AuditEvent;
use App\Enums\HospitalVisitType;
use App\Enums\TagStatus;
use App\Exceptions\AppointmentException;
use App\Http\Controllers\Controller;
use App\Http\Resources\PatientTagResource;
use App\Http\Resources\VisitResource;
use App\Http\Responses\ApiResponse;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\PatientTag;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\Tags\TagManager;
use App\Services\Tags\TagResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Identification tags: inventory, pairing and the scan-to-identify endpoint.
 */
class PatientTagController extends Controller
{
    public const RELATIONS = ['currentAssignment.patient', 'currentAssignment.visit', 'currentAssignment.assignedBy'];

    public function __construct(private TagManager $tags, private TagResolver $resolver) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('tags.view');

        $data = $request->validate([
            'status' => ['nullable', Rule::enum(TagStatus::class)],
            'label' => ['nullable', 'string', 'max:100'],
            'q' => ['nullable', 'string', 'max:60'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $tags = PatientTag::query()
            ->with(self::RELATIONS)
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($data['label'] ?? null, fn ($query, $label) => $query->where('label', $label))
            ->when($data['q'] ?? null, fn ($query, $term) => $query->where(fn ($inner) => $inner
                ->where('code', $this->resolver->normalizeCode($term) ?? $term)
                ->orWhere('rfid_uid', $this->resolver->normalizeUid($term) ?? $term)))
            ->orderBy('id')
            ->paginate($data['per_page'] ?? 50);

        return ApiResponse::success(PatientTagResource::collection($tags), meta: [
            'counts' => PatientTag::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
        ]);
    }

    /**
     * Generate a batch of QR tags for printing.
     */
    public function batch(Request $request): JsonResponse
    {
        Gate::authorize('tags.manage');
        $data = $request->validate([
            'count' => ['required', 'integer', 'min:1', 'max:'.TagManager::MAX_BATCH],
            'label' => ['nullable', 'string', 'max:100'],
        ]);

        $tags = $this->tags->generate($data['count'], $data['label'] ?? null, $request->user());

        return ApiResponse::created(PatientTagResource::collection($tags), "{$tags->count()} tags generated ({$tags->first()->code} – {$tags->last()->code}).");
    }

    /**
     * Register one tag, typically by scanning a blank RFID card.
     */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('tags.manage');
        $data = $this->validateUid($request, null);

        $tag = $this->tags->register($data['rfid_uid'] ?? null, $data['label'] ?? null, $request->user());

        return ApiResponse::created(new PatientTagResource($tag), "Tag {$tag->code} registered.");
    }

    public function show(PatientTag $tag): JsonResponse
    {
        Gate::authorize('tags.view');

        return ApiResponse::success(new PatientTagResource($tag->load([...self::RELATIONS, 'assignments.patient', 'assignments.visit', 'assignments.assignedBy', 'assignments.releasedBy'])));
    }

    /**
     * Link an RFID chip to an existing QR tag, or relabel it.
     */
    public function update(Request $request, PatientTag $tag): JsonResponse
    {
        Gate::authorize('tags.manage');
        $data = $this->validateUid($request, $tag);

        $tag->update([
            ...(array_key_exists('rfid_uid', $data) ? ['rfid_uid' => $data['rfid_uid'] === null ? null : $this->resolver->normalizeUid($data['rfid_uid'])] : []),
            ...(array_key_exists('label', $data) ? ['label' => $data['label']] : []),
        ]);

        return ApiResponse::success(new PatientTagResource($tag->load(self::RELATIONS)), 'Tag updated.');
    }

    /**
     * Scan to pair: tag value + the patient's visit (or the patient, using/opening their active visit).
     */
    public function pair(Request $request, OpenVisit $openVisit): JsonResponse
    {
        Gate::authorize('tags.assign');
        $data = $request->validate([
            'value' => ['required', 'string', 'max:60'],
            'visit_id' => ['required_without:patient_id', 'nullable', 'string', Rule::exists('visits', 'ulid')],
            'patient_id' => ['required_without:visit_id', 'nullable', 'string', Rule::exists('patients', 'ulid')],
            'open_visit' => ['nullable', 'boolean'],
            'replace' => ['nullable', 'boolean'],
        ]);

        $tag = $this->findOrFail($data['value']);

        if (isset($data['visit_id'])) {
            $visit = Visit::query()->where('ulid', $data['visit_id'])->firstOrFail();
            $patient = $visit->patient;
        } else {
            $patient = Patient::query()->where('ulid', $data['patient_id'])->firstOrFail();
            $visit = Visit::query()->active()->where('patient_id', $patient->id)->first();

            if ($visit === null && $request->boolean('open_visit')) {
                Gate::authorize('visits.open');
                $visit = $openVisit->handle($patient, HospitalVisitType::Outpatient, $request->user());
            }

            if ($visit === null) {
                throw AppointmentException::rule('The patient has no active visit. Check them in or open a visit first (or send open_visit=true).');
            }
        }

        $this->tags->pair($tag, $patient, $visit, $request->user(), $request->boolean('replace'));

        return ApiResponse::success(new PatientTagResource($tag->refresh()->load(self::RELATIONS)), "Tag {$tag->code} paired to {$patient->patient_no}.");
    }

    public function release(Request $request, PatientTag $tag): JsonResponse
    {
        Gate::authorize('tags.assign');
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        $this->tags->release($tag, $request->user(), note: $data['note'] ?? null);

        return ApiResponse::success(new PatientTagResource($tag->refresh()->load(self::RELATIONS)), 'Tag released.');
    }

    public function lost(Request $request, PatientTag $tag): JsonResponse
    {
        Gate::authorize('tags.assign');
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        return ApiResponse::success(new PatientTagResource($this->tags->markLost($tag, $request->user(), $data['note'] ?? null)), 'Tag marked as lost.');
    }

    public function retire(Request $request, PatientTag $tag): JsonResponse
    {
        Gate::authorize('tags.manage');
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        return ApiResponse::success(new PatientTagResource($this->tags->retire($tag, $request->user(), $data['note'] ?? null)), 'Tag retired.');
    }

    /**
     * Identify a patient from a scanned QR code or RFID UID.
     */
    public function scan(Request $request, AuditLogger $audit): JsonResponse
    {
        Gate::authorize('tags.scan');
        $data = $request->validate([
            'value' => ['required', 'string', 'max:60'],
            'purpose' => ['nullable', 'string', 'max:100'],
        ]);

        $tag = $this->findOrFail($data['value'])->load(self::RELATIONS);
        $assignment = $tag->currentAssignment?->isActive() ? $tag->currentAssignment : null;
        $patient = $assignment?->patient;
        $alerts = [];

        if ($tag->status === TagStatus::Lost) {
            $alerts[] = ['level' => 'danger', 'message' => 'This tag was reported lost on '.$tag->lost_at?->format('j M Y H:i').'. Confirm the patient\'s identity before continuing.'];
        } elseif ($tag->status === TagStatus::Retired) {
            $alerts[] = ['level' => 'danger', 'message' => 'This tag is retired and should not be in use.'];
        } elseif ($patient === null) {
            $alerts[] = ['level' => 'info', 'message' => 'This tag is not paired to a patient.'];
        }

        if ($patient) {
            $audit->log(AuditEvent::Viewed, $patient, null, array_filter(['via' => 'tag_scan', 'tag' => $tag->code, 'purpose' => $data['purpose'] ?? null]), ['tags', 'phi'], $request->user());
        } else {
            $audit->log(AuditEvent::TagScanned, null, null, ['tag' => $tag->code, 'status' => $tag->status->value], ['tags'], $request->user());
        }

        $visit = $assignment?->visit?->load(VisitController::RELATIONS);

        $appointments = $patient
            ? Appointment::query()->with(['department', 'practitioner.user'])
                ->where('patient_id', $patient->id)
                ->whereDate('start_at', now()->toDateString())
                ->whereNotIn('status', [AppointmentStatus::Cancelled, AppointmentStatus::Rejected, AppointmentStatus::Expired])
                ->orderBy('start_at')
                ->get()
                ->map(fn (Appointment $appointment) => [
                    'id' => $appointment->ulid,
                    'reference' => $appointment->reference,
                    'start_at' => $appointment->start_at->toIso8601String(),
                    'status' => ['value' => $appointment->status->value, 'label' => $appointment->status->label()],
                    'department' => $appointment->department->name,
                    'practitioner' => $appointment->practitioner->displayName(),
                    'queue_number' => $appointment->queue_number,
                ])
            : collect();

        return ApiResponse::success([
            'tag' => ['id' => $tag->ulid, 'code' => $tag->code, 'status' => $tag->status->value, 'has_rfid' => $tag->rfid_uid !== null],
            'patient' => $patient ? [
                'id' => $patient->ulid,
                'patient_no' => $patient->patient_no,
                'full_name' => $patient->fullName(),
                'gender' => $patient->gender?->value,
                'date_of_birth' => $patient->date_of_birth?->toDateString(),
                'age' => $patient->date_of_birth?->age,
                'phone' => $patient->phone,
            ] : null,
            'visit' => $visit ? (new VisitResource($visit))->resolve($request) : null,
            'appointments_today' => $appointments,
            'alerts' => $alerts,
        ], $patient ? 'Patient identified.' : 'Tag found.');
    }

    private function findOrFail(string $value): PatientTag
    {
        return $this->resolver->resolve($value) ?? throw new AppointmentException(404, 'This tag is not registered.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateUid(Request $request, ?PatientTag $tag): array
    {
        $data = $request->validate([
            'rfid_uid' => ['sometimes', 'nullable', 'string', 'max:60'],
            'label' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        if (! empty($data['rfid_uid'])) {
            $uid = $this->resolver->normalizeUid($data['rfid_uid']);

            if ($uid === null) {
                throw ValidationException::withMessages(['rfid_uid' => ['The RFID UID must be 4–32 hexadecimal characters (separators allowed).']]);
            }

            if (PatientTag::query()->where('rfid_uid', $uid)->when($tag, fn ($query) => $query->whereKeyNot($tag->id))->exists()) {
                throw ValidationException::withMessages(['rfid_uid' => ['This RFID chip is already registered to another tag.']]);
            }
        }

        return $data;
    }
}
