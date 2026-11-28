<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Appointments\BookAppointment;
use App\Actions\Appointments\CancelAppointment;
use App\Actions\Appointments\ExpireUnpaidAppointments;
use App\Actions\Appointments\RescheduleAppointment;
use App\Enums\ActorType;
use App\Enums\AppointmentChannel;
use App\Enums\VisitType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\RescheduleAppointmentRequest;
use App\Http\Requests\Api\V1\StoreMyAppointmentRequest;
use App\Http\Resources\AppointmentResource;
use App\Http\Responses\ApiResponse;
use App\Models\Appointment;
use App\Models\Department;
use App\Models\Patient;
use App\Models\Practitioner;
use App\Services\PatientBookingRules;
use App\Services\Payments\AppointmentPayments;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Patient app: the signed-in patient's own appointments.
 */
class MyAppointmentController extends Controller
{
    public function index(Request $request, ExpireUnpaidAppointments $expireUnpaid): JsonResponse
    {
        $patient = $this->ownPatient($request);
        $expireUnpaid->handle();

        $appointments = Appointment::query()
            ->with(AppointmentController::RELATIONS)
            ->where('patient_id', $patient->id)
            ->when($request->input('scope') === 'upcoming', fn ($query) => $query->upcoming())
            ->when($request->input('scope') === 'past', fn ($query) => $query->where('start_at', '<', now()))
            ->orderByDesc('start_at')
            ->paginate(20);

        return ApiResponse::success(AppointmentResource::collection($appointments));
    }

    public function store(StoreMyAppointmentRequest $request, BookAppointment $book, AppointmentPayments $payments): JsonResponse
    {
        Gate::authorize('appointments.create_own');
        $patient = $this->ownPatient($request);

        $appointment = $book->handle(
            patient: $patient,
            practitioner: $request->filled('practitioner')
                ? Practitioner::query()->with('department')->where('ulid', $request->input('practitioner'))->firstOrFail()
                : null,
            department: $request->filled('department')
                ? Department::query()->where('slug', $request->input('department'))->firstOrFail()
                : null,
            start: CarbonImmutable::parse($request->input('start_at'))->setTimezone(config('app.timezone')),
            channel: AppointmentChannel::PatientApp,
            visitType: VisitType::tryFrom((string) $request->input('visit_type')) ?? VisitType::New,
            reason: $request->input('reason'),
            actor: $request->user(),
        );

        $payments->requestIfDue($appointment, 'booking', $request->user(), ActorType::Patient);

        return ApiResponse::created(new AppointmentResource($appointment->refresh()->load(AppointmentController::RELATIONS)), 'Appointment requested.');
    }

    public function cancel(Request $request, Appointment $appointment, CancelAppointment $cancel, PatientBookingRules $rules): JsonResponse
    {
        Gate::authorize('cancelOwn', $appointment);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $rules->assertCanCancel($appointment);

        $cancel->handle($appointment, $request->user(), ActorType::Patient, $data['reason'] ?? 'Cancelled by patient');

        return ApiResponse::success(new AppointmentResource($appointment->refresh()->load(AppointmentController::RELATIONS)), 'Appointment cancelled.');
    }

    public function reschedule(RescheduleAppointmentRequest $request, Appointment $appointment, RescheduleAppointment $reschedule, PatientBookingRules $rules): JsonResponse
    {
        Gate::authorize('rescheduleOwn', $appointment);
        $rules->assertCanReschedule($appointment);

        $reschedule->handle(
            $appointment,
            CarbonImmutable::parse($request->input('start_at'))->setTimezone(config('app.timezone')),
            $request->filled('practitioner') ? Practitioner::query()->where('ulid', $request->input('practitioner'))->firstOrFail() : null,
            $request->user(),
            ActorType::Patient,
            $request->input('reason'),
        );

        return ApiResponse::success(new AppointmentResource($appointment->refresh()->load(AppointmentController::RELATIONS)), 'Appointment rescheduled.');
    }

    private function ownPatient(Request $request): Patient
    {
        $patient = Patient::query()->where('user_id', $request->user()->id)->first();

        abort_if($patient === null, 403, 'No patient record is linked to this account.');

        return $patient;
    }
}
