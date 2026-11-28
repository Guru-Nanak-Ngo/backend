<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Visits\CheckOutVisit;
use App\Actions\Visits\OpenVisit;
use App\Enums\HospitalVisitType;
use App\Enums\VisitStatus;
use App\Exceptions\AppointmentException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreVisitRequest;
use App\Http\Resources\VisitResource;
use App\Http\Responses\ApiResponse;
use App\Models\Department;
use App\Models\Patient;
use App\Models\Practitioner;
use App\Models\Visit;
use App\Services\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class VisitController extends Controller
{
    public const RELATIONS = ['patient', 'appointment', 'department', 'practitioner.user', 'openedBy', 'closedBy', 'activeTagAssignments.tag'];

    public function index(Request $request, Settings $settings): JsonResponse
    {
        Gate::authorize('viewAny', Visit::class);

        $data = $request->validate([
            'status' => ['nullable', Rule::enum(VisitStatus::class)],
            'type' => ['nullable', Rule::enum(HospitalVisitType::class)],
            'department' => ['nullable', 'string'],
            'q' => ['nullable', 'string', 'max:100'],
            'stale' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $visits = Visit::query()
            ->with(self::RELATIONS)
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($data['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when($data['department'] ?? null, fn ($query, $slug) => $query->whereRelation('department', 'slug', $slug))
            ->when($data['q'] ?? null, fn ($query, $term) => $query->where(fn ($inner) => $inner
                ->where('visit_no', strtoupper($term))
                ->orWhereHas('patient', fn ($patient) => $patient->search($term))))
            ->when($request->boolean('stale'), fn ($query) => $query->active()
                ->where('type', HospitalVisitType::Outpatient)
                ->where('opened_at', '<', now()->subHours((int) $settings->get('visits.stale_after_hours'))))
            ->latest('opened_at')
            ->latest('id')
            ->paginate($data['per_page'] ?? 25);

        return ApiResponse::success(VisitResource::collection($visits));
    }

    /**
     * Walk-in, emergency or admission. Returns the existing visit (200) if one is already active.
     */
    public function store(StoreVisitRequest $request, OpenVisit $open): JsonResponse
    {
        Gate::authorize('create', Visit::class);

        $patient = Patient::query()->where('ulid', $request->input('patient_id'))->firstOrFail();
        $existing = Visit::query()->active()->where('patient_id', $patient->id)->first();

        $visit = $open->handle(
            $patient,
            HospitalVisitType::from($request->input('type')),
            $request->user(),
            department: $request->filled('department') ? Department::query()->where('slug', $request->input('department'))->first() : null,
            practitioner: $request->filled('practitioner') ? Practitioner::query()->where('ulid', $request->input('practitioner'))->first() : null,
            location: $request->input('location'),
            notes: $request->input('notes'),
        );

        $resource = new VisitResource($visit->load(self::RELATIONS));

        return $existing
            ? ApiResponse::success($resource, 'This patient already has an active visit.')
            : ApiResponse::created($resource, 'Visit opened.');
    }

    public function show(Visit $visit): JsonResponse
    {
        Gate::authorize('view', $visit);

        return ApiResponse::success(new VisitResource($visit->load(self::RELATIONS)));
    }

    public function update(Request $request, Visit $visit): JsonResponse
    {
        if (! $visit->isActive()) {
            throw AppointmentException::rule('A checked-out visit cannot be changed.');
        }

        Gate::authorize('update', $visit);

        $data = $request->validate([
            'type' => ['sometimes', Rule::enum(HospitalVisitType::class)],
            'location' => ['sometimes', 'nullable', 'string', 'max:150'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $visit->update($data);

        return ApiResponse::success(new VisitResource($visit->load(self::RELATIONS)), 'Visit updated.');
    }

    public function checkout(Request $request, Visit $visit, CheckOutVisit $checkOut): JsonResponse
    {
        Gate::authorize('checkout', $visit);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $visit = $checkOut->handle($visit, $request->user(), $data['reason'] ?? null);

        return ApiResponse::success(new VisitResource($visit->load(self::RELATIONS)), 'Patient checked out.');
    }

    public function forPatient(Patient $patient): JsonResponse
    {
        Gate::authorize('viewAny', Visit::class);

        return ApiResponse::success(VisitResource::collection(
            Visit::query()->with(self::RELATIONS)->where('patient_id', $patient->id)->latest('opened_at')->paginate(25)
        ));
    }
}
