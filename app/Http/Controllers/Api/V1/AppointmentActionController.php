<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Appointments\ApproveAppointment;
use App\Actions\Appointments\CancelAppointment;
use App\Actions\Appointments\CheckInAppointment;
use App\Actions\Appointments\CompleteAppointment;
use App\Actions\Appointments\MarkNoShow;
use App\Actions\Appointments\RejectAppointment;
use App\Actions\Appointments\RescheduleAppointment;
use App\Actions\Appointments\StartConsultation;
use App\Enums\ActorType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\RescheduleAppointmentRequest;
use App\Http\Resources\AppointmentResource;
use App\Http\Responses\ApiResponse;
use App\Models\Appointment;
use App\Models\Practitioner;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Staff lifecycle actions: POST /appointments/{id}/{action}.
 */
class AppointmentActionController extends Controller
{
    public function approve(Request $request, Appointment $appointment, ApproveAppointment $action): JsonResponse
    {
        Gate::authorize('approve', $appointment);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        return $this->respond($action->handle($appointment, $request->user(), $data['note'] ?? null), 'Appointment approved.');
    }

    public function reject(Request $request, Appointment $appointment, RejectAppointment $action): JsonResponse
    {
        Gate::authorize('reject', $appointment);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->respond($action->handle($appointment, $request->user(), $data['reason']), 'Appointment declined.');
    }

    public function cancel(Request $request, Appointment $appointment, CancelAppointment $action): JsonResponse
    {
        Gate::authorize('cancel', $appointment);
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->respond($action->handle($appointment, $request->user(), ActorType::Staff, $data['reason']), 'Appointment cancelled.');
    }

    public function reschedule(RescheduleAppointmentRequest $request, Appointment $appointment, RescheduleAppointment $action): JsonResponse
    {
        Gate::authorize('reschedule', $appointment);

        $practitioner = $request->filled('practitioner')
            ? Practitioner::query()->where('ulid', $request->input('practitioner'))->firstOrFail()
            : null;

        return $this->respond($action->handle(
            $appointment,
            CarbonImmutable::parse($request->input('start_at'))->setTimezone(config('app.timezone')),
            $practitioner,
            $request->user(),
            ActorType::Staff,
            $request->input('reason'),
        ), 'Appointment rescheduled.');
    }

    public function checkIn(Request $request, Appointment $appointment, CheckInAppointment $action): JsonResponse
    {
        Gate::authorize('checkIn', $appointment);

        $appointment = $action->handle($appointment, $request->user());

        return $this->respond($appointment, "Checked in. Queue number {$appointment->queue_number}.");
    }

    public function start(Request $request, Appointment $appointment, StartConsultation $action): JsonResponse
    {
        Gate::authorize('start', $appointment);

        return $this->respond($action->handle($appointment, $request->user()), 'Consultation started.');
    }

    public function complete(Request $request, Appointment $appointment, CompleteAppointment $action): JsonResponse
    {
        Gate::authorize('complete', $appointment);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        return $this->respond($action->handle($appointment, $request->user(), $data['note'] ?? null), 'Appointment completed.');
    }

    public function noShow(Request $request, Appointment $appointment, MarkNoShow $action): JsonResponse
    {
        Gate::authorize('markNoShow', $appointment);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        return $this->respond($action->handle($appointment, $request->user(), $data['note'] ?? null), 'Marked as no-show.');
    }

    private function respond(Appointment $appointment, string $message): JsonResponse
    {
        return ApiResponse::success(
            new AppointmentResource($appointment->refresh()->load([...AppointmentController::RELATIONS, 'statusChanges.actor'])),
            $message,
        );
    }
}
