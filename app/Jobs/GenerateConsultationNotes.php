<?php

namespace App\Jobs;

use App\Enums\AuditEvent;
use App\Enums\ConsultationStatus;
use App\Models\Consultation;
use App\Services\Ai\ConsultationNoteWriter;
use App\Services\AuditLogger;
use Illuminate\Foundation\Bus\Dispatchable;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Runs after the HTTP response is sent (dispatchAfterResponse), so no queue worker is needed.
 * $final: true when the session was stopped (status → draft_ready / failed);
 * false for a mid-session draft (status unchanged).
 */
class GenerateConsultationNotes
{
    use Dispatchable;

    public function __construct(public int $consultationId, public bool $final = true) {}

    public function handle(ConsultationNoteWriter $writer, AuditLogger $audit): void
    {
        $consultation = Consultation::query()->find($this->consultationId);

        if ($consultation === null || $consultation->status === ConsultationStatus::Signed) {
            return;
        }

        try {
            $result = $writer->write($consultation);
        } catch (HttpException $exception) {
            $consultation->update([
                'ai_error' => $exception->getMessage(),
                'status' => $this->final ? ConsultationStatus::Failed : $consultation->status,
                'draft_notes' => $consultation->draft_notes ?? ConsultationNoteWriter::blank(),
            ]);
            $audit->log(AuditEvent::ConsultationNotesFailed, $consultation, null, ['error' => $exception->getMessage()], ['consultations', 'ai']);

            return;
        }

        $consultation->refresh();

        if ($consultation->status === ConsultationStatus::Signed) {
            return;
        }

        $consultation->update([
            'draft_notes' => $result['notes'],
            'ai_model' => $result['model'],
            'ai_generated_at' => now(),
            'ai_error' => null,
            'status' => $this->final ? ConsultationStatus::DraftReady : $consultation->status,
        ]);

        $audit->log(AuditEvent::ConsultationNotesGenerated, $consultation, null, ['model' => $result['model'], 'final' => $this->final], ['consultations', 'ai']);
    }
}
