<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ActorType;
use App\Http\Controllers\Controller;
use App\Http\Resources\AppointmentResource;
use App\Http\Resources\PaymentResource;
use App\Http\Responses\ApiResponse;
use App\Models\Appointment;
use App\Models\Payment;
use App\Rules\KenyanPhone;
use App\Services\Payments\AppointmentPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Staff collecting an appointment's fee.
 */
class AppointmentPaymentController extends Controller
{
    public function __construct(private AppointmentPayments $payments) {}

    public function mpesa(Request $request, Appointment $appointment): JsonResponse
    {
        Gate::authorize('payments.collect');
        $data = $request->validate(['phone' => ['nullable', 'string', new KenyanPhone]]);

        $payment = $this->payments->requestMpesa($appointment, $data['phone'] ?? null, $request->user(), ActorType::Staff);

        return $this->respond($appointment, $payment, 'M-Pesa prompt sent to the patient\'s phone.');
    }

    public function cash(Request $request, Appointment $appointment): JsonResponse
    {
        Gate::authorize('payments.collect');
        $data = $request->validate(['reference' => ['nullable', 'string', 'max:100']]);

        $payment = $this->payments->recordCash($appointment, $request->user(), $data['reference'] ?? null);

        return $this->respond($appointment, $payment, 'Cash payment recorded.');
    }

    public function waive(Request $request, Appointment $appointment): JsonResponse
    {
        Gate::authorize('payments.waive');
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $payment = $this->payments->waive($appointment, $request->user(), $data['reason']);

        return $this->respond($appointment, $payment, 'Fee waived.');
    }

    private function respond(Appointment $appointment, Payment $payment, string $message): JsonResponse
    {
        return ApiResponse::success([
            'payment' => (new PaymentResource($payment->load('initiator')))->resolve(),
            'appointment' => (new AppointmentResource($appointment->refresh()->load([...AppointmentController::RELATIONS, 'statusChanges.actor', 'payments'])))->resolve(),
        ], $message);
    }
}
