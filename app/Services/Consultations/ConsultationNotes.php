<?php

namespace App\Services\Consultations;

use App\Actions\Appointments\CompleteAppointment;
use App\Enums\AppointmentStatus;
use App\Enums\AuditEvent;
use App\Enums\ConsultationStatus;
use App\Exceptions\AppointmentException;
use App\Jobs\GenerateConsultationNotes;
use App\Models\Consultation;
use App\Models\User;
use App\Services\Ai\ConsultationNoteWriter;
use App\Services\AuditLogger;
use App\Services\Settings;

/**
 * Ending the session, AI drafts, doctor edits and the final signature.
 */
class ConsultationNotes
{
    public function __construct(private AuditLogger $audit, private Settings $settings) {}

    /**
     * Stop recording. With AI on and a transcript, a draft is generated after the response.
     */
    public function stop(Consultation $consultation, ?User $doctor): Consultation
    {
        if (! in_array($consultation->status, [ConsultationStatus::AwaitingConsent, ConsultationStatus::Recording, ConsultationStatus::Paused], true)) {
            throw AppointmentException::rule('This consultation has already been stopped.');
        }

        $hasTranscript = trim($consultation->transcript()) !== '';
        $generate = $hasTranscript && $this->settings->get('ai.notes_enabled');

        $consultation->update([
            'ended_at' => now(),
            'status' => $generate ? ConsultationStatus::Processing : ConsultationStatus::DraftReady,
            'draft_notes' => $consultation->draft_notes ?? ConsultationNoteWriter::blank(),
            'ai_error' => $generate ? null : ($hasTranscript ? null : 'Nothing was recorded. Write the notes manually.'),
        ]);

        $this->audit->log(AuditEvent::ConsultationStopped, $consultation, null, ['segments' => $consultation->segments()->count(), 'ai_draft' => $generate], ['consultations'], $doctor);

        if ($generate) {
            GenerateConsultationNotes::dispatchAfterResponse($consultation->id, true);
        }

        return $consultation;
    }

    /**
     * Ask Claude for a (new) draft: mid-session while recording, or regenerate after stopping.
     */
    public function requestDraft(Consultation $consultation): Consultation
    {
        if (! $this->settings->get('ai.notes_enabled')) {
            throw AppointmentException::rule('AI consultation notes are turned off. Write the notes manually.');
        }

        if (trim($consultation->transcript()) === '') {
            throw AppointmentException::rule('Nothing has been recorded yet.');
        }

        $live = in_array($consultation->status, [ConsultationStatus::Recording, ConsultationStatus::Paused], true);

        if (! $live && ! in_array($consultation->status, [ConsultationStatus::DraftReady, ConsultationStatus::Failed], true)) {
            throw AppointmentException::rule('A draft cannot be generated for this consultation now.');
        }

        if (! $live) {
            $consultation->update(['status' => ConsultationStatus::Processing, 'ai_error' => null]);
        }

        GenerateConsultationNotes::dispatchAfterResponse($consultation->id, ! $live);

        return $consultation;
    }

    /**
     * @param  array<string, mixed>  $changes  partial notes, keys from ConsultationNoteWriter::FIELDS
     */
    public function edit(Consultation $consultation, array $changes, User $doctor): Consultation
    {
        $this->assertEditable($consultation);

        $consultation->update(['draft_notes' => [...($consultation->draft_notes ?? ConsultationNoteWriter::blank()), ...$changes]]);
        $this->audit->log(AuditEvent::ConsultationNotesEdited, $consultation, null, ['fields' => array_keys($changes)], ['consultations'], $doctor);

        return $consultation;
    }

    public function sign(Consultation $consultation, User $doctor, bool $completeAppointment = false): Consultation
    {
        $this->assertEditable($consultation);

        $notes = $consultation->draft_notes ?? [];

        if (blank($notes['assessment'] ?? null) && blank($notes['plan'] ?? null)) {
            throw AppointmentException::rule('Add at least an assessment or a plan before signing.');
        }

        $consultation->update([
            'final_notes' => $notes,
            'status' => ConsultationStatus::Signed,
            'signed_by' => $doctor->id,
            'signed_at' => now(),
            'ended_at' => $consultation->ended_at ?? now(),
        ]);

        $this->audit->log(AuditEvent::ConsultationSigned, $consultation, null, ['ai_assisted' => $consultation->ai_model !== null, 'model' => $consultation->ai_model], ['consultations'], $doctor);

        $appointment = $consultation->appointment;

        if ($completeAppointment && $appointment->status === AppointmentStatus::InProgress) {
            app(CompleteAppointment::class)->handle($appointment, $doctor, 'Consultation notes signed');
        }

        return $consultation;
    }

    private function assertEditable(Consultation $consultation): void
    {
        match ($consultation->status) {
            ConsultationStatus::Signed => throw AppointmentException::rule('Signed notes cannot be changed.'),
            ConsultationStatus::Processing => throw AppointmentException::rule('The AI draft is still being written. Try again in a moment.'),
            ConsultationStatus::DraftReady, ConsultationStatus::Failed => null,
            default => throw AppointmentException::rule('Stop the consultation before editing or signing the notes.'),
        };
    }
}
