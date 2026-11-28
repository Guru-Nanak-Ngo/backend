<?php

namespace App\Services\Consultations;

use App\Enums\AuditEvent;
use App\Enums\ConsultationStatus;
use App\Exceptions\AppointmentException;
use App\Models\Appointment;
use App\Models\Consultation;
use App\Models\ConsultationSegment;
use App\Models\User;
use App\Models\Visit;
use App\Services\AuditLogger;
use App\Services\Settings;
use App\Services\Speech\AzureSpeechTranscriber;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * The live part of a consultation: open, consent, stream audio / typed text, pause, resume.
 * Audit entries never contain transcript text.
 */
class ConsultationSessions
{
    public function __construct(
        private AuditLogger $audit,
        private Settings $settings,
        private AzureSpeechTranscriber $transcriber,
    ) {}

    /**
     * Opened when the doctor starts the consultation. Idempotent per appointment.
     */
    public function open(Appointment $appointment, User $doctor): Consultation
    {
        $existing = Consultation::query()->where('appointment_id', $appointment->id)->first();

        if ($existing) {
            return $existing;
        }

        $consultation = Consultation::query()->create([
            'appointment_id' => $appointment->id,
            'visit_id' => Visit::query()->active()->where('patient_id', $appointment->patient_id)->value('id'),
            'patient_id' => $appointment->patient_id,
            'practitioner_id' => $appointment->practitioner_id,
            'status' => ConsultationStatus::AwaitingConsent,
            'language' => $this->settings->get('ai.default_language'),
            'started_at' => now(),
        ])->refresh();

        $this->audit->log(AuditEvent::ConsultationStarted, $consultation, null, ['appointment' => $appointment->reference], ['consultations'], $doctor);

        return $consultation;
    }

    public function confirmConsent(Consultation $consultation, User $doctor, ?string $language = null): Consultation
    {
        if ($consultation->status !== ConsultationStatus::AwaitingConsent) {
            throw AppointmentException::rule('Consent has already been recorded for this consultation.');
        }

        $consultation->update([
            'status' => ConsultationStatus::Recording,
            'consent_confirmed_at' => now(),
            'consent_confirmed_by' => $doctor->id,
            'language' => $language ?? $consultation->language,
        ]);

        $this->audit->log(AuditEvent::ConsultationConsent, $consultation, null, ['consent' => 'confirmed', 'language' => $consultation->language], ['consultations', 'consent'], $doctor);

        return $consultation;
    }

    /**
     * Transcribe one audio chunk and append it. The audio is deleted immediately.
     * Re-sending an already stored sequence returns the stored segment (safe retries).
     *
     * @return array{segment: ConsultationSegment, duplicate: bool}
     */
    public function appendAudio(Consultation $consultation, UploadedFile $chunk, int $sequence, ?int $durationMs): array
    {
        try {
            $this->assertStreaming($consultation);

            if ($existing = $consultation->segments()->where('sequence', $sequence)->first()) {
                return ['segment' => $existing, 'duplicate' => true];
            }

            $format = strtolower($chunk->getClientOriginalExtension()) === 'ogg' || str_contains((string) $chunk->getMimeType(), 'ogg') ? 'ogg' : 'wav';
            $result = $this->transcriber->transcribe((string) file_get_contents($chunk->getRealPath()), $format, $consultation->language);
        } finally {
            @unlink($chunk->getRealPath());
        }

        return ['segment' => $this->storeSegment($consultation, $sequence, 'audio', $result['text'], $durationMs, $result['confidence']), 'duplicate' => false];
    }

    /**
     * Typed or dictated text (fallback when the mic or transcription is unavailable).
     */
    public function appendText(Consultation $consultation, string $text, ?int $sequence = null): ConsultationSegment
    {
        if (! in_array($consultation->status, [ConsultationStatus::Recording, ConsultationStatus::Paused], true)) {
            throw AppointmentException::rule('Notes can only be added while the consultation is in progress.');
        }

        $sequence ??= $consultation->nextSequence();

        if ($existing = $consultation->segments()->where('sequence', $sequence)->first()) {
            return $existing;
        }

        return $this->storeSegment($consultation, $sequence, 'typed', trim($text), null, null);
    }

    public function pause(Consultation $consultation, User $doctor): Consultation
    {
        return $this->switch($consultation, ConsultationStatus::Recording, ConsultationStatus::Paused, AuditEvent::ConsultationPaused, $doctor, 'Only a recording consultation can be paused.');
    }

    public function resume(Consultation $consultation, User $doctor): Consultation
    {
        return $this->switch($consultation, ConsultationStatus::Paused, ConsultationStatus::Recording, AuditEvent::ConsultationResumed, $doctor, 'Only a paused consultation can be resumed.');
    }

    public function cancel(Consultation $consultation, ?User $actor): void
    {
        if (in_array($consultation->status, [ConsultationStatus::Signed, ConsultationStatus::Cancelled], true)) {
            return;
        }

        $consultation->update(['status' => ConsultationStatus::Cancelled, 'ended_at' => $consultation->ended_at ?? now()]);
        $this->audit->log(AuditEvent::ConsultationCancelled, $consultation, null, null, ['consultations'], $actor);
    }

    private function assertStreaming(Consultation $consultation): void
    {
        if (! $this->settings->get('ai.notes_enabled')) {
            throw AppointmentException::rule('AI consultation notes are turned off. Type your notes instead, or ask an administrator to enable them.');
        }

        match ($consultation->status) {
            ConsultationStatus::AwaitingConsent => throw AppointmentException::rule('Confirm the patient has consented to recording before turning the microphone on.'),
            ConsultationStatus::Paused => throw AppointmentException::rule('The consultation is paused. Resume it to keep recording.'),
            ConsultationStatus::Recording => null,
            default => throw AppointmentException::rule('This consultation is no longer recording.'),
        };
    }

    private function storeSegment(Consultation $consultation, int $sequence, string $source, string $text, ?int $durationMs, ?float $confidence): ConsultationSegment
    {
        return DB::transaction(fn () => $consultation->segments()->firstOrCreate(['sequence' => $sequence], [
            'source' => $source,
            'text' => $text,
            'duration_ms' => $durationMs,
            'confidence' => $confidence,
            'received_at' => now(),
        ]));
    }

    private function switch(Consultation $consultation, ConsultationStatus $from, ConsultationStatus $to, AuditEvent $event, User $doctor, string $message): Consultation
    {
        if ($consultation->status !== $from) {
            throw AppointmentException::rule($message);
        }

        $consultation->update(['status' => $to]);
        $this->audit->log($event, $consultation, ['status' => $from->value], ['status' => $to->value], ['consultations'], $doctor);

        return $consultation;
    }
}
