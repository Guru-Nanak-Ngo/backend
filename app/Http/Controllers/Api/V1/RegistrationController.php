<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Patients\MergePatient;
use App\Actions\Patients\RegisterPatient;
use App\Enums\AppointmentStatus;
use App\Enums\IdentificationType;
use App\Enums\RegistrationStatus;
use App\Exceptions\AppointmentException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\RegisterPatientRequest;
use App\Http\Resources\AppointmentResource;
use App\Http\Resources\PatientResource;
use App\Http\Responses\ApiResponse;
use App\Models\Appointment;
use App\Models\Patient;
use App\Services\Registration\PatientMatcher;
use App\Services\Registration\ShaVerification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Reception registration: find existing records → SHA lookup → manual KYC.
 */
class RegistrationController extends Controller
{
    /**
     * Today's (or a given day's) upcoming appointments whose patient still needs registering.
     */
    public function queue(Request $request): JsonResponse
    {
        Gate::authorize('patients.register');
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);

        $appointments = Appointment::query()
            ->with(AppointmentController::RELATIONS)
            ->whereDate('start_at', $data['date'] ?? now()->toDateString())
            ->whereIn('status', [AppointmentStatus::PendingPayment, AppointmentStatus::Pending, AppointmentStatus::Approved])
            ->whereHas('patient', fn ($query) => $query->where('registration_status', RegistrationStatus::Provisional))
            ->orderBy('start_at')
            ->get();

        return ApiResponse::success(AppointmentResource::collection($appointments), meta: ['count' => $appointments->count()]);
    }

    /**
     * Step 1: does this person already exist?
     */
    public function search(Request $request, PatientMatcher $matcher): JsonResponse
    {
        Gate::authorize('patients.register');
        $data = $request->validate([
            'patient_id' => ['nullable', 'string', Rule::exists('patients', 'ulid')],
            'first_name' => ['nullable', 'string', 'max:80'],
            'last_name' => ['nullable', 'string', 'max:80'],
            'phone' => ['nullable', 'string', 'max:20'],
            'date_of_birth' => ['nullable', 'date'],
            'identification_type' => ['nullable', Rule::enum(IdentificationType::class)],
            'identification_number' => ['nullable', 'string', 'max:30'],
        ]);

        $patient = isset($data['patient_id']) ? Patient::query()->where('ulid', $data['patient_id'])->first() : null;
        $criteria = [
            'first_name' => $data['first_name'] ?? $patient?->first_name,
            'last_name' => $data['last_name'] ?? $patient?->last_name,
            'phone' => $data['phone'] ?? $patient?->phone,
            'date_of_birth' => $data['date_of_birth'] ?? $patient?->date_of_birth?->toDateString(),
            'identification_number' => $data['identification_number'] ?? $patient?->identification_number,
        ];

        if (! array_filter([$criteria['phone'], $criteria['date_of_birth'], $criteria['identification_number']])) {
            return ApiResponse::error('Provide a phone number, date of birth or identification number to search with.', 422);
        }

        $candidates = $matcher->candidates($criteria, $patient)->map(fn (array $candidate) => [
            'patient' => (new PatientResource($candidate['patient']))->resolve($request),
            'match_score' => $candidate['score'],
            'reasons' => $candidate['reasons'],
        ]);

        return ApiResponse::success($candidates, $candidates->isEmpty() ? 'No existing records found.' : "{$candidates->count()} possible match(es) found.");
    }

    /**
     * Step 2a: start SHA verification — sends an OTP to the member's phone.
     */
    public function shaConsent(Request $request, ShaVerification $sha): JsonResponse
    {
        Gate::authorize('patients.register');
        $data = $request->validate([
            'identification_type' => ['required', Rule::enum(IdentificationType::class)],
            'identification_number' => ['required', 'string', 'max:30'],
            'patient_id' => ['nullable', 'string'],
        ]);

        $type = IdentificationType::from($data['identification_type']);
        $current = isset($data['patient_id']) ? Patient::query()->where('ulid', $data['patient_id'])->first() : null;

        if ($existing = $sha->existingPatientWith($type, $data['identification_number'], $current)) {
            return ApiResponse::success([
                'existing_patient' => (new PatientResource($existing))->resolve($request),
            ], "This {$type->label()} already belongs to {$existing->patient_no}. Merge instead of registering again.");
        }

        $consent = $sha->requestConsent($type, $data['identification_number'], $request->user());

        return ApiResponse::success([
            'request_id' => $consent->requestId,
            'masked_phone' => $consent->maskedPhone,
            'expires_at' => $consent->expiresAt->toIso8601String(),
        ], "SHA sent a verification code to {$consent->maskedPhone}. Ask the patient for it.");
    }

    /**
     * Step 2b: exchange the OTP for the member's details (prefill; nothing is saved yet).
     */
    public function shaVerify(Request $request, ShaVerification $sha): JsonResponse
    {
        Gate::authorize('patients.register');
        $data = $request->validate([
            'request_id' => ['required', 'string'],
            'otp' => ['required', 'string', 'max:10'],
        ]);

        $member = $sha->verify($data['request_id'], $data['otp'], $request->user());

        return ApiResponse::success([
            'request_id' => $data['request_id'],
            'member' => $member->toArray(),
            'valid_until' => now()->addMinutes(ShaVerification::VERIFIED_TTL_MINUTES)->toIso8601String(),
        ], 'SHA member verified. Review the details and complete registration.');
    }

    /**
     * Step 3: complete registration (from SHA or manual KYC).
     */
    public function register(RegisterPatientRequest $request, Patient $patient, RegisterPatient $register, ShaVerification $sha): JsonResponse
    {
        Gate::authorize('patients.register');

        if ($patient->isRegistered()) {
            throw AppointmentException::rule('This patient is already registered. Use the patient profile to update details.');
        }

        $member = null;

        if ($request->input('method') === 'sha') {
            $member = $sha->verifiedMember($request->input('sha_request_id'));

            if ($member === null) {
                throw AppointmentException::rule('The SHA verification has expired or was not completed. Verify the patient on SHA again.');
            }
        }

        $kyc = collect($request->validated())->except(['method', 'sha_request_id', 'national_id'])->filter(fn ($value) => $value !== null)->all();

        $patient = $register->handle($patient, $request->input('method'), $kyc, $request->user(), $member);

        if ($member) {
            $sha->forget($request->input('sha_request_id'));
        }

        return ApiResponse::success(new PatientResource($patient->load('coverages')), "Patient {$patient->patient_no} registered.");
    }

    /**
     * Merge a provisional duplicate into the patient's existing record.
     */
    public function merge(Request $request, Patient $patient, MergePatient $merge): JsonResponse
    {
        Gate::authorize('patients.merge');
        $data = $request->validate(['into_patient_id' => ['required', 'string']]);

        $target = Patient::withTrashed()->where('ulid', $data['into_patient_id'])->firstOrFail();
        $target = $merge->handle($patient, $target, $request->user());

        return ApiResponse::success(new PatientResource($target->load('coverages')), "Record merged into {$target->patient_no}.");
    }
}
