<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ConsultationStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\ConsultationResource;
use App\Http\Responses\ApiResponse;
use App\Models\Appointment;
use App\Models\Consultation;
use App\Models\Patient;
use App\Services\Consultations\ConsultationNotes;
use App\Services\Consultations\ConsultationSessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Doctor consultation sessions, used by the "take notes" mobile app.
 */
class ConsultationController extends Controller
{
    public const RELATIONS = ['appointment', 'patient', 'practitioner.user', 'visit.latestVitals', 'segments', 'signer'];

    public function __construct(private ConsultationSessions $sessions) {}

    /**
     * The signed-in doctor's current session: what the take-notes app joins.
     */
    public function active(Request $request): JsonResponse
    {
        Gate::authorize('consultations.conduct');

        $consultation = Consultation::query()
            ->with(self::RELATIONS)
            ->where('practitioner_id', $request->user()->practitioner?->id ?? 0)
            ->whereIn('status', ConsultationStatus::joinable())
            ->latest('started_at')
            ->latest('id')
            ->first();

        if ($consultation === null) {
            return ApiResponse::error('No active consultation. Start one from the doctor queue.', 404);
        }

        return ApiResponse::success(new ConsultationResource($consultation));
    }

    public function show(Consultation $consultation): JsonResponse
    {
        Gate::authorize('view', $consultation);

        return ApiResponse::success(new ConsultationResource($consultation->load(self::RELATIONS)));
    }

    public function forAppointment(Appointment $appointment): JsonResponse
    {
        Gate::authorize('consultations.view');

        $consultation = Consultation::query()->where('appointment_id', $appointment->id)->first();

        if ($consultation === null) {
            return ApiResponse::error('This appointment has no consultation yet.', 404);
        }

        return ApiResponse::success(new ConsultationResource($consultation->load(self::RELATIONS)));
    }

    public function consent(Request $request, Consultation $consultation): JsonResponse
    {
        Gate::authorize('conduct', $consultation);
        $data = $request->validate([
            'confirmed' => ['accepted'],
            'language' => ['nullable', Rule::in(['en-KE', 'sw-KE'])],
        ], ['confirmed.accepted' => 'Confirm that the patient agreed to the consultation being recorded.']);

        $this->sessions->confirmConsent($consultation, $request->user(), $data['language'] ?? null);

        return $this->respond($consultation, 'Consent recorded. You can start recording.');
    }

    /**
     * Streaming endpoint: one short audio chunk per request, in order.
     */
    public function audio(Request $request, Consultation $consultation): JsonResponse
    {
        Gate::authorize('conduct', $consultation);
        $data = $request->validate([
            'chunk' => ['required', 'file', 'max:1024', 'mimetypes:audio/wav,audio/x-wav,audio/wave,audio/vnd.wave,audio/ogg,application/ogg,audio/opus'],
            'sequence' => ['required', 'integer', 'min:0', 'max:100000'],
            'duration_ms' => ['nullable', 'integer', 'min:0', 'max:30000'],
        ], [
            'chunk.max' => 'Audio chunks must be 1 MB or smaller (about 30 seconds). Send shorter chunks.',
            'chunk.mimetypes' => 'Send 16 kHz mono WAV (PCM) or OGG/Opus audio.',
        ]);

        $result = $this->sessions->appendAudio($consultation, $request->file('chunk'), (int) $data['sequence'], $data['duration_ms'] ?? null);

        return ApiResponse::success([
            'sequence' => $result['segment']->sequence,
            'text' => $result['segment']->text,
            'duplicate' => $result['duplicate'],
            'next_sequence' => $consultation->nextSequence(),
        ], $result['duplicate'] ? 'Chunk already received.' : 'Chunk transcribed.', $result['duplicate'] ? 200 : 201);
    }

    public function transcript(Request $request, Consultation $consultation): JsonResponse
    {
        Gate::authorize('conduct', $consultation);
        $data = $request->validate([
            'text' => ['required', 'string', 'max:5000'],
            'sequence' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]);

        $segment = $this->sessions->appendText($consultation, $data['text'], $data['sequence'] ?? null);

        return ApiResponse::created(['sequence' => $segment->sequence, 'text' => $segment->text, 'next_sequence' => $consultation->nextSequence()], 'Note added.');
    }

    public function pause(Request $request, Consultation $consultation): JsonResponse
    {
        Gate::authorize('conduct', $consultation);

        return $this->respond($this->sessions->pause($consultation, $request->user()), 'Recording paused.');
    }

    public function resume(Request $request, Consultation $consultation): JsonResponse
    {
        Gate::authorize('conduct', $consultation);

        return $this->respond($this->sessions->resume($consultation, $request->user()), 'Recording resumed.');
    }

    /**
     * End the session. The AI draft (if enabled) is written after this response: poll GET until draft_ready.
     */
    public function stop(Request $request, Consultation $consultation, ConsultationNotes $notes): JsonResponse
    {
        Gate::authorize('conduct', $consultation);

        $consultation = $notes->stop($consultation, $request->user());

        return $consultation->status === ConsultationStatus::Processing
            ? $this->respond($consultation, 'Consultation stopped. Claude is drafting the notes.', 202)
            : $this->respond($consultation, 'Consultation stopped. Write the notes and sign them.');
    }

    public function draft(Request $request, Consultation $consultation, ConsultationNotes $notes): JsonResponse
    {
        Gate::authorize('conduct', $consultation);

        return $this->respond($notes->requestDraft($consultation), 'Claude is drafting the notes.', 202);
    }

    public function updateNotes(Request $request, Consultation $consultation, ConsultationNotes $notes): JsonResponse
    {
        Gate::authorize('conduct', $consultation);

        $nullableText = ['sometimes', 'nullable', 'string', 'max:20000'];
        $data = $request->validate([
            'chief_complaint' => $nullableText,
            'history_of_present_illness' => $nullableText,
            'examination' => $nullableText,
            'assessment' => $nullableText,
            'plan' => $nullableText,
            'follow_up' => $nullableText,
            'patient_advice' => $nullableText,
            'diagnoses' => ['sometimes', 'array', 'max:20'],
            'diagnoses.*.description' => ['required', 'string', 'max:500'],
            'diagnoses.*.icd10' => ['nullable', 'string', 'max:10'],
            'diagnoses.*.certainty' => ['required', Rule::in(['confirmed', 'provisional', 'differential'])],
            'medications' => ['sometimes', 'array', 'max:30'],
            'medications.*.name' => ['required', 'string', 'max:200'],
            'medications.*.dose' => ['nullable', 'string', 'max:100'],
            'medications.*.route' => ['nullable', 'string', 'max:50'],
            'medications.*.frequency' => ['nullable', 'string', 'max:100'],
            'medications.*.duration' => ['nullable', 'string', 'max:100'],
            'investigations' => ['sometimes', 'array', 'max:30'],
            'investigations.*' => ['string', 'max:300'],
            'red_flags' => ['sometimes', 'array', 'max:20'],
            'red_flags.*' => ['string', 'max:300'],
            'missing_information' => ['sometimes', 'array', 'max:30'],
            'missing_information.*' => ['string', 'max:300'],
        ]);

        return $this->respond($notes->edit($consultation, $data, $request->user()), 'Notes saved.');
    }

    public function sign(Request $request, Consultation $consultation, ConsultationNotes $notes): JsonResponse
    {
        Gate::authorize('sign', $consultation);
        $data = $request->validate(['complete_appointment' => ['nullable', 'boolean']]);

        $notes->sign($consultation, $request->user(), (bool) ($data['complete_appointment'] ?? false));

        return $this->respond($consultation, 'Consultation notes signed.');
    }

    /**
     * Signed consultations of a patient, newest first.
     */
    public function forPatient(Patient $patient): JsonResponse
    {
        Gate::authorize('consultations.view');

        $consultations = Consultation::query()
            ->with(['appointment', 'practitioner.user', 'signer'])
            ->where('patient_id', $patient->id)
            ->where('status', ConsultationStatus::Signed)
            ->latest('signed_at')
            ->paginate(20);

        return ApiResponse::success(ConsultationResource::collection($consultations));
    }

    private function respond(Consultation $consultation, string $message, int $status = 200): JsonResponse
    {
        return ApiResponse::success(new ConsultationResource($consultation->refresh()->load(self::RELATIONS)), $message, $status);
    }
}
