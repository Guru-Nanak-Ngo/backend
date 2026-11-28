<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Appointments\BookAppointment;
use App\Actions\Appointments\CancelAppointment;
use App\Actions\Appointments\ExpireUnpaidAppointments;
use App\Actions\Appointments\RescheduleAppointment;
use App\Enums\ActorType;
use App\Enums\AppointmentChannel;
use App\Enums\PatientSource;
use App\Enums\VisitType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PublicAvailabilityRequest;
use App\Http\Requests\Api\V1\PublicBookingRequest;
use App\Http\Requests\Api\V1\PublicLookupRequest;
use App\Http\Resources\PublicAppointmentResource;
use App\Http\Responses\ApiResponse;
use App\Models\Appointment;
use App\Models\Department;
use App\Models\Patient;
use App\Models\Practitioner;
use App\Rules\KenyanPhone;
use App\Services\Availability\AvailabilityService;
use App\Services\Availability\SlotPresenter;
use App\Services\BookingManageToken;
use App\Services\FeeResolver;
use App\Services\PatientBookingRules;
use App\Services\Payments\AppointmentPayments;
use App\Services\Settings;
use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Unauthenticated booking API for the public web page.
 */
class PublicBookingController extends Controller
{
    /**
     * Poll this long after an STK push before asking Daraja directly.
     */
    public const QUERY_AFTER_SECONDS = 30;

    public function __construct(private Settings $settings, private BookingManageToken $tokens) {}

    /**
     * Everything the booking page needs to render its rules (works even when booking is closed).
     */
    public function config(): JsonResponse
    {
        $s = $this->settings;

        return ApiResponse::success([
            'hospital' => [
                'name' => $s->get('hospital.name'),
                'phone' => $s->get('hospital.phone'),
                'email' => $s->get('hospital.email'),
                'address' => $s->get('hospital.address'),
            ],
            'booking' => [
                'enabled' => $s->get('appointments.public_booking_enabled'),
                'requires_approval' => $s->get('appointments.require_approval_public'),
                'min_lead_minutes' => $s->get('appointments.min_lead_minutes'),
                'max_days_ahead' => $s->get('appointments.max_days_ahead'),
                'allow_cancel' => $s->get('appointments.allow_patient_cancel'),
                'allow_reschedule' => $s->get('appointments.allow_patient_reschedule'),
                'cancel_cutoff_hours' => $s->get('appointments.cancel_cutoff_hours'),
                'max_reschedules' => $s->get('appointments.max_reschedules'),
            ],
            'payments' => [
                'fees_enabled' => $s->get('billing.appointment_fees_enabled'),
                'payment_timing' => $s->get('billing.payment_timing'),
                'payment_window_minutes' => $s->get('billing.payment_window_minutes'),
                'currency' => $s->get('billing.currency'),
                'mpesa_enabled' => $s->get('mpesa.enabled'),
            ],
            'visit_types' => collect(VisitType::cases())->map(fn (VisitType $type) => ['value' => $type->value, 'label' => $type->label()]),
            'timezone' => config('app.timezone'),
        ]);
    }

    public function departments(): JsonResponse
    {
        $departments = Department::query()
            ->bookableOnline()
            ->whereHas('practitioners', fn ($query) => $query->bookableOnline())
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (Department $department) => [
                'slug' => $department->slug,
                'name' => $department->name,
                'description' => $department->description,
            ]);

        return ApiResponse::success($departments);
    }

    public function practitioners(string $slug): JsonResponse
    {
        $department = Department::query()->bookableOnline()->where('slug', $slug)->firstOrFail();

        $practitioners = $department->practitioners()->bookableOnline()->with('user')->get()
            ->map(fn (Practitioner $practitioner) => [
                'id' => $practitioner->ulid,
                'name' => $practitioner->displayName(),
                'title' => $practitioner->title,
                'specialty' => $practitioner->specialty,
                'bio' => $practitioner->bio,
            ])
            ->sortBy('name')
            ->values();

        return ApiResponse::success($practitioners);
    }

    public function availability(PublicAvailabilityRequest $request, AvailabilityService $availability, SlotPresenter $presenter): JsonResponse
    {
        $department = Department::query()->bookableOnline()->where('slug', $request->input('department'))->firstOrFail();
        $from = CarbonImmutable::parse($request->input('date_from'));
        $to = CarbonImmutable::parse($request->input('date_to', $request->input('date_from')));

        if ($request->filled('practitioner')) {
            $practitioner = $department->practitioners()->bookableOnline()->with('department')
                ->where('ulid', $request->input('practitioner'))->firstOrFail();
            $slots = $availability->forPractitioner($practitioner, $from, $to, forPatients: true);
        } else {
            $slots = $availability->forDepartment($department, $from, $to, forPatients: true);
        }

        return ApiResponse::success($presenter->present($slots, withPractitioners: false));
    }

    /**
     * Price for the patient's choice (amount 0 / required false while fees are off).
     */
    public function feeQuote(Request $request, FeeResolver $fees): JsonResponse
    {
        return ApiResponse::success(AppointmentFeeController::quoteFrom($request, $fees));
    }

    public function store(PublicBookingRequest $request, BookAppointment $book, AppointmentPayments $payments): JsonResponse
    {
        $department = Department::query()->where('slug', $request->input('department'))->firstOrFail();
        $practitioner = $request->filled('practitioner')
            ? Practitioner::query()->with('department')->where('ulid', $request->input('practitioner'))->firstOrFail()
            : null;

        $appointment = DB::transaction(function () use ($request, $book, $department, $practitioner): Appointment {
            $patient = $this->findOrRegisterPatient($request);

            return $book->handle(
                patient: $patient,
                practitioner: $practitioner,
                department: $department,
                start: CarbonImmutable::parse($request->input('start_at'))->setTimezone(config('app.timezone')),
                channel: AppointmentChannel::PublicWeb,
                visitType: VisitType::tryFrom((string) $request->input('visit_type')) ?? VisitType::New,
                reason: $request->input('reason'),
            );
        });

        $payments->requestIfDue($appointment, 'booking', null, ActorType::Patient);

        return ApiResponse::created(
            $this->withToken($appointment->refresh()),
            $appointment->status->value === 'approved'
                ? 'Your appointment is confirmed.'
                : 'Your appointment request has been received.',
        );
    }

    /**
     * Find a booking by reference + phone and issue a manage token.
     */
    public function lookup(PublicLookupRequest $request, ExpireUnpaidAppointments $expireUnpaid): JsonResponse
    {
        $appointment = Appointment::query()
            ->where('reference', Appointment::normalizeReference($request->input('reference')))
            ->first();

        $phone = PhoneNumber::normalize($request->input('phone'));

        if ($appointment === null || $phone === null || ! hash_equals($appointment->patient->phone, $phone)) {
            return ApiResponse::error('We could not find a booking with those details.', 404);
        }

        $expireUnpaid->handle($appointment);

        return ApiResponse::success($this->withToken($appointment));
    }

    public function show(Request $request, string $reference, ExpireUnpaidAppointments $expireUnpaid): JsonResponse
    {
        $appointment = $this->authorizedAppointment($request, $reference);
        $expireUnpaid->handle($appointment);

        return ApiResponse::success($this->present($appointment));
    }

    public function cancel(Request $request, string $reference, CancelAppointment $cancel, PatientBookingRules $rules): JsonResponse
    {
        $appointment = $this->authorizedAppointment($request, $reference);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $rules->assertCanCancel($appointment);
        $cancel->handle($appointment, null, ActorType::Patient, $data['reason'] ?? 'Cancelled online by patient');

        return ApiResponse::success($this->present($appointment->refresh()), 'Your appointment has been cancelled.');
    }

    public function reschedule(Request $request, string $reference, RescheduleAppointment $reschedule, PatientBookingRules $rules): JsonResponse
    {
        $appointment = $this->authorizedAppointment($request, $reference);
        $data = $request->validate([
            'start_at' => ['required', 'date', 'after:now'],
            'practitioner' => ['nullable', 'string'],
        ]);

        $rules->assertCanReschedule($appointment);

        $practitioner = isset($data['practitioner'])
            ? Practitioner::query()->bookableOnline()->where('ulid', $data['practitioner'])->firstOrFail()
            : null;

        $reschedule->handle(
            $appointment,
            CarbonImmutable::parse($data['start_at'])->setTimezone(config('app.timezone')),
            $practitioner,
            null,
            ActorType::Patient,
        );

        return ApiResponse::success($this->present($appointment->refresh()), 'Your appointment has been rescheduled.');
    }

    /**
     * (Re)send the M-Pesa STK prompt, optionally to a different Safaricom number.
     */
    public function pay(Request $request, string $reference, AppointmentPayments $payments): JsonResponse
    {
        $appointment = $this->authorizedAppointment($request, $reference);
        $data = $request->validate(['phone' => ['nullable', 'string', new KenyanPhone]]);

        $payments->requestMpesa($appointment, $data['phone'] ?? null, null, ActorType::Patient);

        return ApiResponse::success(
            $this->paymentState($appointment->refresh()),
            'Check your phone and enter your M-Pesa PIN to complete the payment.',
        );
    }

    /**
     * Poll after an STK push. Falls back to asking Daraja if the callback is late.
     */
    public function paymentStatus(Request $request, string $reference, AppointmentPayments $payments, ExpireUnpaidAppointments $expireUnpaid): JsonResponse
    {
        $appointment = $this->authorizedAppointment($request, $reference);
        $latest = $appointment->payments()->reorder()->latest('id')->first();

        if ($latest && ! $latest->status->isFinal() && $latest->created_at->lt(now()->subSeconds(self::QUERY_AFTER_SECONDS))) {
            Cache::lock('mpesa-query:'.$latest->id, 15)->get(fn () => $payments->query($latest));
        }

        $expireUnpaid->handle($appointment->refresh());

        return ApiResponse::success($this->paymentState($appointment->refresh()));
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentState(Appointment $appointment): array
    {
        $latest = $appointment->payments()->reorder()->latest('id')->first();

        return [
            'appointment' => $this->present($appointment),
            'payment' => $latest ? [
                'method' => $latest->method->value,
                'status' => $latest->status->value,
                'message' => $latest->result_desc,
                'receipt' => $latest->mpesa_receipt,
                'phone' => PhoneNumber::mask($latest->phone),
                'requested_at' => $latest->created_at->toIso8601String(),
            ] : null,
        ];
    }

    /**
     * Resolve {reference} and require a valid X-Booking-Token for it.
     */
    private function authorizedAppointment(Request $request, string $reference): Appointment
    {
        $appointment = Appointment::query()->where('reference', Appointment::normalizeReference($reference))->first();

        abort_if($appointment === null, 404);

        abort_unless(
            $this->tokens->isValidFor($request->header(BookingManageToken::HEADER), $appointment),
            401,
            'Your session has expired. Please look up your booking again.',
        );

        return $appointment;
    }

    private function findOrRegisterPatient(PublicBookingRequest $request): Patient
    {
        $existing = Patient::query()
            ->duplicateOf($request->input('phone'), $request->input('date_of_birth'), $request->input('first_name'))
            ->first();

        if ($existing) {
            if (blank($existing->email) && $request->filled('email')) {
                $existing->update(['email' => $request->input('email')]);
            }

            return $existing;
        }

        return Patient::query()->create([
            ...$request->only(['first_name', 'last_name', 'other_names', 'gender', 'date_of_birth', 'phone', 'email']),
            'source' => PatientSource::Public,
        ])->refresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Appointment $appointment): array
    {
        return (new PublicAppointmentResource($appointment->load(['patient', 'department', 'practitioner.user'])))->resolve();
    }

    /**
     * @return array<string, mixed>
     */
    private function withToken(Appointment $appointment): array
    {
        return [
            'appointment' => $this->present($appointment),
            'manage_token' => $this->tokens->issue($appointment),
            'manage_token_expires_at' => $this->tokens->expiresAt(),
        ];
    }
}
