<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\AppointmentStatus;
use App\Enums\ConsultationStatus;
use App\Jobs\GenerateConsultationNotes;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Consultation;
use App\Models\Practitioner;
use App\Models\User;
use App\Models\Visit;
use App\Models\VitalSign;
use App\Services\Ai\ConsultationNoteWriter;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class ConsultationNotesTest extends TestCase
{
    use RefreshDatabase;

    private User $doctor;

    private Consultation $consultation;

    private const NOTES = [
        'chief_complaint' => 'Fever for two days',
        'history_of_present_illness' => 'Two days of fever and headache, no cough.',
        'examination' => 'Throat erythematous, no exudate.',
        'assessment' => 'Likely viral pharyngitis.',
        'diagnoses' => [['description' => 'Acute pharyngitis', 'icd10' => 'J02.9', 'certainty' => 'provisional']],
        'plan' => 'Symptomatic treatment, review if worse.',
        'medications' => [['name' => 'Paracetamol', 'dose' => '1 g', 'route' => 'oral', 'frequency' => 'three times daily', 'duration' => '3 days']],
        'investigations' => [],
        'follow_up' => 'Return in 3 days if fever persists.',
        'patient_advice' => 'Drink plenty of fluids.',
        'red_flags' => ['Temperature 38.6 °C'],
        'missing_information' => [],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-30 09:20'));
        $this->doctor = $this->actingAsRole('doctor');
        $practitioner = Practitioner::factory()->create(['user_id' => $this->doctor->id]);
        $appointment = Appointment::factory()->for($practitioner)->status(AppointmentStatus::InProgress)->at('2026-11-30 09:00')->create();
        $visit = Visit::factory()->for($appointment->patient)->create(['appointment_id' => $appointment->id, 'chief_complaint' => 'Fever', 'triage_status' => 'done', 'triage_priority' => 'urgent']);
        VitalSign::factory()->for($visit)->create(['temperature_c' => 38.6, 'early_warning_score' => 1, 'warning_level' => 'low', 'flags' => [['field' => 'temperature_c', 'severity' => 'warning', 'message' => 'Fever (≥ 38 °C)']]]);
        $this->consultation = Consultation::factory()->recording()->create(['appointment_id' => $appointment->id, 'visit_id' => $visit->id]);
        $this->consultation->segments()->createMany([
            ['sequence' => 0, 'source' => 'audio', 'text' => 'Nimekuwa na homa siku mbili, headache pia.', 'received_at' => now()],
            ['sequence' => 1, 'source' => 'typed', 'text' => 'Throat erythematous, no exudate.', 'received_at' => now()],
        ]);
        app(Settings::class)->set('ai', ['notes_enabled' => true]);
    }

    public function test_stop_dispatches_draft_generation_after_the_response(): void
    {
        Bus::fake();

        $this->postJson("/api/v1/consultations/{$this->consultation->ulid}/stop")
            ->assertStatus(202)
            ->assertJsonPath('message', 'Consultation stopped. Claude is drafting the notes.')
            ->assertJsonPath('data.status', 'processing');

        Bus::assertDispatchedAfterResponse(GenerateConsultationNotes::class, fn ($job) => $job->consultationId === $this->consultation->id && $job->final);
    }

    public function test_stop_then_poll_gets_claude_draft(): void
    {
        $history = $this->fakeClaude([$this->claudeMessage(self::NOTES)]);

        $this->postJson("/api/v1/consultations/{$this->consultation->ulid}/stop")->assertStatus(202);

        $this->getJson("/api/v1/consultations/{$this->consultation->ulid}")
            ->assertOk()
            ->assertJsonPath('data.status', 'draft_ready')
            ->assertJsonPath('data.draft_notes.assessment', 'Likely viral pharyngitis.')
            ->assertJsonPath('data.draft_notes.medications.0.name', 'Paracetamol')
            ->assertJsonPath('data.ai.model', 'claude-opus-5-5')
            ->assertJsonPath('data.allowed_actions', ['edit_notes', 'generate_draft', 'sign']);

        $prompt = json_decode((string) $history[0]['request']->getBody(), true)['messages'][0]['content'];
        $this->assertStringContainsString('Nimekuwa na homa siku mbili', $prompt);
        $this->assertStringContainsString('[1, typed by doctor] Throat erythematous', $prompt);
        $this->assertStringContainsString('temperature 38.6 °C', $prompt);
        $this->assertStringContainsString('Flags: Fever (≥ 38 °C)', $prompt);
        $this->assertStringContainsString('Triage priority: urgent', $prompt);
        $this->assertSame(1, AuditLog::query()->where('event', 'consultation_notes_generated')->count());
    }

    public function test_claude_failure_marks_session_failed_with_readable_error(): void
    {
        $this->fakeClaude([new Response(529, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']]))]);

        $this->postJson("/api/v1/consultations/{$this->consultation->ulid}/stop")->assertStatus(202);

        $this->getJson("/api/v1/consultations/{$this->consultation->ulid}")
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.ai.error', 'Claude request failed (overloaded_error). Try again.')
            ->assertJsonPath('data.allowed_actions', ['generate_draft', 'edit_notes', 'sign']);
    }

    public function test_regenerate_after_failure(): void
    {
        $this->consultation->update(['status' => ConsultationStatus::Failed, 'ai_error' => 'x']);
        $this->fakeClaude([$this->claudeMessage(self::NOTES)]);

        $this->postJson("/api/v1/consultations/{$this->consultation->ulid}/draft")->assertStatus(202);

        $this->assertSame('draft_ready', $this->consultation->fresh()->status->value);
        $this->assertNull($this->consultation->fresh()->ai_error);
    }

    public function test_mid_session_draft_keeps_recording(): void
    {
        $this->fakeClaude([$this->claudeMessage(self::NOTES)]);

        $this->postJson("/api/v1/consultations/{$this->consultation->ulid}/draft")->assertStatus(202);

        $fresh = $this->consultation->fresh();
        $this->assertSame('recording', $fresh->status->value);
        $this->assertSame('Likely viral pharyngitis.', $fresh->draft_notes['assessment']);
    }

    public function test_stop_with_ai_disabled_gives_blank_notes_to_write_manually(): void
    {
        app(Settings::class)->set('ai', ['notes_enabled' => false]);
        Bus::fake();

        $response = $this->postJson("/api/v1/consultations/{$this->consultation->ulid}/stop")
            ->assertOk()
            ->assertJsonPath('message', 'Consultation stopped. Write the notes and sign them.')
            ->assertJsonPath('data.status', 'draft_ready');

        $this->assertEquals(ConsultationNoteWriter::blank(), $response->json('data.draft_notes'));

        Bus::assertNothingDispatched();
    }

    public function test_doctor_edits_and_signs_notes(): void
    {
        $this->consultation->update(['status' => ConsultationStatus::DraftReady, 'draft_notes' => self::NOTES, 'ai_model' => 'claude-opus-5-5']);

        $this->patchJson("/api/v1/consultations/{$this->consultation->ulid}/notes", [
            'assessment' => 'Viral pharyngitis.',
            'medications' => [['name' => 'Paracetamol', 'dose' => '500 mg', 'route' => 'oral', 'frequency' => 'tds', 'duration' => '3 days']],
        ])->assertOk()
            ->assertJsonPath('data.draft_notes.assessment', 'Viral pharyngitis.')
            ->assertJsonPath('data.draft_notes.plan', 'Symptomatic treatment, review if worse.');

        $this->postJson("/api/v1/consultations/{$this->consultation->ulid}/sign", ['complete_appointment' => true])
            ->assertOk()
            ->assertJsonPath('message', 'Consultation notes signed.')
            ->assertJsonPath('data.status', 'signed')
            ->assertJsonPath('data.final_notes.medications.0.dose', '500 mg')
            ->assertJsonPath('data.signed.by', $this->doctor->name);

        $this->assertSame(AppointmentStatus::Completed, $this->consultation->appointment->fresh()->status);
        $this->assertTrue(AuditLog::query()->where('event', 'consultation_signed')->sole()->new_values['ai_assisted']);
    }

    public function test_signed_notes_are_immutable(): void
    {
        $this->consultation->update(['status' => ConsultationStatus::Signed, 'final_notes' => self::NOTES, 'signed_at' => now()]);

        $this->patchJson("/api/v1/consultations/{$this->consultation->ulid}/notes", ['assessment' => 'changed'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Signed notes cannot be changed.');
    }

    public function test_cannot_sign_without_assessment_or_plan(): void
    {
        $this->consultation->update(['status' => ConsultationStatus::DraftReady, 'draft_notes' => ConsultationNoteWriter::blank()]);

        $this->postJson("/api/v1/consultations/{$this->consultation->ulid}/sign")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Add at least an assessment or a plan before signing.');
    }

    public function test_cannot_edit_while_still_recording(): void
    {
        $this->patchJson("/api/v1/consultations/{$this->consultation->ulid}/notes", ['assessment' => 'x'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Stop the consultation before editing or signing the notes.');
    }

    public function test_invalid_diagnosis_certainty_returns_422(): void
    {
        $this->consultation->update(['status' => ConsultationStatus::DraftReady, 'draft_notes' => self::NOTES]);

        $this->patchJson("/api/v1/consultations/{$this->consultation->ulid}/notes", ['diagnoses' => [['description' => 'X', 'certainty' => 'maybe']]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['diagnoses.0.certainty']);
    }

    public function test_completing_the_appointment_stops_a_live_session(): void
    {
        Bus::fake();

        $this->postJson("/api/v1/appointments/{$this->consultation->appointment->ulid}/complete")->assertOk();

        $this->assertSame('processing', $this->consultation->fresh()->status->value);
        Bus::assertDispatchedAfterResponse(GenerateConsultationNotes::class);
    }

    public function test_patient_history_lists_signed_consultations_only(): void
    {
        $this->consultation->update(['status' => ConsultationStatus::Signed, 'final_notes' => self::NOTES, 'signed_at' => now(), 'signed_by' => $this->doctor->id]);
        Consultation::factory()->create(['patient_id' => $this->consultation->patient_id]);

        $this->getJson("/api/v1/patients/{$this->consultation->patient->ulid}/consultations")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.final_notes.chief_complaint', 'Fever for two days');
    }

    public function test_other_doctor_cannot_sign(): void
    {
        $this->consultation->update(['status' => ConsultationStatus::DraftReady, 'draft_notes' => self::NOTES]);
        $this->actingAsRole('doctor');

        $this->postJson("/api/v1/consultations/{$this->consultation->ulid}/sign")->assertForbidden();
    }

    public function test_schema_requires_every_field_and_forbids_extras(): void
    {
        $schema = ConsultationNoteWriter::schema();

        $this->assertFalse($schema['additionalProperties']);
        $this->assertSame(array_keys($schema['properties']), $schema['required']);
        $this->assertSame(array_keys(ConsultationNoteWriter::blank()), ConsultationNoteWriter::FIELDS);
    }
}
