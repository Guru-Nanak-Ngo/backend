<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Appointments\BookAppointment;
use App\Actions\Appointments\ExpireUnpaidAppointments;
use App\Enums\AppointmentChannel;
use App\Enums\VisitType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexAppointmentRequest;
use App\Http\Requests\Api\V1\StoreAppointmentRequest;
use App\Http\Requests\Api\V1\UpdateAppointmentRequest;
use App\Http\Resources\AppointmentResource;
use App\Http\Responses\ApiResponse;
use App\Models\Appointment;
use App\Models\Department;
use App\Models\Patient;
use App\Models\Practitioner;
use App\Services\AiAgent\AiAgentAccess;
use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class AppointmentController extends Controller
{
    public const RELATIONS = ['patient', 'department', 'practitioner.user'];

    public function __construct(private ExpireUnpaidAppointments $expireUnpaid) {}

    public function index(IndexAppointmentRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', Appointment::class);
        $this->expireUnpaid->handle();

        $appointments = Appointment::query()
            ->with(self::RELATIONS)
            ->when($request->filled('status'), fn ($query) => $query->whereIn('status', $request->input('status')))
            ->when($request->filled('date'), fn ($query) => $query->whereDate('start_at', $request->input('date')))
            ->when($request->filled('from'), fn ($query) => $query->where('start_at', '>=', CarbonImmutable::parse($request->input('from'))->startOfDay()))
            ->when($request->filled('to'), fn ($query) => $query->where('start_at', '<=', CarbonImmutable::parse($request->input('to'))->endOfDay()))
            ->when($request->filled('department'), fn ($query) => $query->whereRelation('department', 'slug', $request->input('department')))
            ->when($request->filled('practitioner'), fn ($query) => $query->whereRelation('practitioner', 'ulid', $request->input('practitioner')))
            ->when($request->filled('patient'), fn ($query) => $query->whereRelation('patient', 'ulid', $request->input('patient')))
            ->when($request->filled('channel'), fn ($query) => $query->where('channel', $request->input('channel')))
            ->when($request->filled('payment_status'), fn ($query) => $query->where('payment_status', $request->input('payment_status')))
            ->when($request->boolean('mine'), fn ($query) => $query->where('practitioner_id', $request->user()->practitioner?->id ?? 0))
            ->when($request->filled('q'), function ($query) use ($request): void {
                $term = $request->string('q')->trim()->toString();
                $query->where(fn ($inner) => $inner
                    ->where('reference', Appointment::normalizeReference($term))
                    ->orWhereHas('patient', fn ($patient) => $patient->search($term)));
            })
            ->orderBy('start_at', $request->input('direction', 'asc'))
            ->orderBy('id')
            ->paginate($request->integer('per_page', 25));

        return ApiResponse::success(AppointmentResource::collection($appointments));
    }

    /**
     * Staff booking for an existing or a newly registered patient.
     */
    public function store(StoreAppointmentRequest $request, BookAppointment $book): JsonResponse
    {
        Gate::authorize('create', Appointment::class);

        $appointment = DB::transaction(function () use ($request, $book): Appointment {
            $patient = $request->filled('patient_id')
                ? Patient::query()->where('ulid', $request->input('patient_id'))->firstOrFail()
                : $this->resolveNewPatient($request);

            return $book->handle(
                patient: $patient,
                practitioner: $request->filled('practitioner')
                    ? Practitioner::query()->with('department')->where('ulid', $request->input('practitioner'))->firstOrFail()
                    : null,
                department: $request->filled('department')
                    ? Department::query()->where('slug', $request->input('department'))->firstOrFail()
                    : null,
                start: CarbonImmutable::parse($request->input('start_at'))->setTimezone(config('app.timezone')),
                channel: match (true) {
                    $request->boolean('walk_in') => AppointmentChannel::WalkIn,
                    $request->user()->hasRole(AiAgentAccess::ROLE) => AppointmentChannel::AiAgent,
                    default => AppointmentChannel::Staff,
                },
                visitType: VisitType::tryFrom((string) $request->input('visit_type')) ?? VisitType::New,
                reason: $request->input('reason'),
                actor: $request->user(),
                staffNotes: $request->input('staff_notes'),
            );
        });

        return ApiResponse::created(new AppointmentResource($appointment->load(self::RELATIONS)), 'Appointment booked.');
    }

    public function show(Appointment $appointment): JsonResponse
    {
        Gate::authorize('view', $appointment);
        $this->expireUnpaid->handle($appointment);

        return ApiResponse::success(new AppointmentResource($appointment->load([...self::RELATIONS, 'statusChanges.actor', 'payments.initiator'])));
    }

    public function update(UpdateAppointmentRequest $request, Appointment $appointment): JsonResponse
    {
        Gate::authorize('update', $appointment);

        $appointment->update($request->validated());

        return ApiResponse::success(new AppointmentResource($appointment->load(self::RELATIONS)), 'Appointment updated.');
    }

    /**
     * Inline registration during booking; reuses an existing record when it is clearly the same person.
     */
    private function resolveNewPatient(StoreAppointmentRequest $request): Patient
    {
        $data = $request->validated('patient');

        $existing = empty($data['date_of_birth'])
            ? null
            : Patient::query()->duplicateOf($data['phone'], $data['date_of_birth'], $data['first_name'])->first();

        return $existing ?? Patient::query()->create([
            ...$data,
            'phone' => PhoneNumber::normalize($data['phone']),
            'source' => match (true) {
                $request->boolean('walk_in') => 'walk_in',
                $request->user()->hasRole(AiAgentAccess::ROLE) => 'ai_agent',
                default => 'staff',
            },
            'registered_by' => $request->user()->id,
        ])->refresh();
    }
}
