<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Consultation;
use App\Models\Practitioner;
use App\Models\User;
use App\Models\Visit;
use App\Models\VitalSign;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ConsultationSessionTest extends TestCase
{
    use RefreshDatabase;

    private User $doctor;

    private Appointment $appointment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-30 09:05'));
        $this->doctor = $this->actingAsRole('doctor', ['name' => 'Dr Asha']);
        $practitioner = Practitioner::factory()->create(['user_id' => $this->doctor->id]);
        $this->appointment = Appointment::factory()->for($practitioner)->status(AppointmentStatus::CheckedIn)->at('2026-11-30 09:00')->create();
        $visit = Visit::factory()->for($this->appointment->patient)->create(['appointment_id' => $this->appointment->id, 'triage_status' => 'done', 'triage_priority' => 'urgent', 'chief_complaint' => 'Fever']);
        VitalSign::factory()->for($visit)->create(['temperature_c' => 38.6]);
        app(Settings::class)->set('ai', ['notes_enabled' => true, 'azure_speech_key' => 'azure-key', 'azure_speech_region' => 'southafricanorth']);
    }

    private function start(): Consultation
    {
        $this->postJson("/api/v1/appointments/{$this->appointment->ulid}/start")->assertOk();

        return Consultation::query()->sole();
    }

    private function recording(): Consultation
    {
        $consultation = $this->start();
        $this->postJson("/api/v1/consultations/{$consultation->ulid}/consent", ['confirmed' => true])->assertOk();

        return $consultation->refresh();
    }

    private function wav(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('chunk.wav', 'RIFF'.str_repeat("\0", 2000))->mimeType('audio/wav');
    }

    private function fakeAzure(string $text = 'Fever for two days with headache.'): void
    {
        Http::fake(['southafricanorth.stt.speech.microsoft.com/*' => Http::response([
            'RecognitionStatus' => 'Success', 'DisplayText' => $text, 'NBest' => [['Confidence' => 0.91, 'Display' => $text]],
        ])]);
    }

    public function test_starting_the_consultation_opens_a_session_awaiting_consent(): void
    {
        $consultation = $this->start();

        $this->assertSame('awaiting_consent', $consultation->status->value);
        $this->assertSame('en-KE', $consultation->language);
        $this->assertSame(1, AuditLog::query()->where('event', 'consultation_started')->count());
    }

    public function test_active_endpoint_returns_the_doctors_session_with_patient_context(): void
    {
        $consultation = $this->start();

        $this->getJson('/api/v1/consultations/active')
            ->assertOk()
            ->assertJsonPath('data.id', $consultation->ulid)
            ->assertJsonPath('data.status', 'awaiting_consent')
            ->assertJsonPath('data.patient.id', $this->appointment->patient->ulid)
            ->assertJsonPath('data.context.triage.priority', 'urgent')
            ->assertJsonPath('data.context.latest_vitals.temperature_c', 38.6)
            ->assertJsonPath('data.next_sequence', 0)
            ->assertJsonPath('data.allowed_actions', ['confirm_consent']);
    }

    public function test_active_endpoint_returns_404_when_no_session(): void
    {
        $this->getJson('/api/v1/consultations/active')
            ->assertNotFound()
            ->assertJsonPath('message', 'No active consultation. Start one from the doctor queue.');
    }

    public function test_another_doctor_does_not_see_or_control_the_session(): void
    {
        $consultation = $this->start();
        $this->actingAsRole('doctor');

        $this->getJson('/api/v1/consultations/active')->assertNotFound();
        $this->postJson("/api/v1/consultations/{$consultation->ulid}/consent", ['confirmed' => true])->assertForbidden();
    }

    public function test_consent_is_required_and_audited(): void
    {
        $consultation = $this->start();

        $this->postJson("/api/v1/consultations/{$consultation->ulid}/consent", ['confirmed' => false])
            ->assertUnprocessable()
            ->assertJsonPath('errors.confirmed.0', 'Confirm that the patient agreed to the consultation being recorded.');

        $this->postJson("/api/v1/consultations/{$consultation->ulid}/consent", ['confirmed' => true, 'language' => 'sw-KE'])
            ->assertOk()
            ->assertJsonPath('data.status', 'recording')
            ->assertJsonPath('data.language', 'sw-KE')
            ->assertJsonPath('data.consent.confirmed', true);

        $this->assertSame(['consultations', 'consent'], AuditLog::query()->where('event', 'consultation_consent')->sole()->tags);
    }

    public function test_audio_before_consent_returns_422(): void
    {
        $consultation = $this->start();
        Http::fake();

        $this->post("/api/v1/consultations/{$consultation->ulid}/audio", ['chunk' => $this->wav(), 'sequence' => 0])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Confirm the patient has consented to recording before turning the microphone on.');

        Http::assertNothingSent();
    }

    public function test_audio_chunk_is_transcribed_and_stored_without_keeping_audio(): void
    {
        $this->fakeAzure();
        $consultation = $this->recording();
        $chunk = $this->wav();
        $path = $chunk->getRealPath();

        $this->post("/api/v1/consultations/{$consultation->ulid}/audio", ['chunk' => $chunk, 'sequence' => 0, 'duration_ms' => 9800])
            ->assertCreated()
            ->assertJsonPath('data.text', 'Fever for two days with headache.')
            ->assertJsonPath('data.next_sequence', 1);

        $this->assertFileDoesNotExist($path);
        $segment = $consultation->segments()->sole();
        $this->assertSame('audio', $segment->source);
        $this->assertSame(9800, $segment->duration_ms);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'language=en-KE'));
        $this->assertStringNotContainsString('Fever for two days', json_encode(AuditLog::query()->get()->toArray()));
    }

    public function test_resent_chunk_is_not_transcribed_twice(): void
    {
        $this->fakeAzure();
        $consultation = $this->recording();

        $this->post("/api/v1/consultations/{$consultation->ulid}/audio", ['chunk' => $this->wav(), 'sequence' => 0])->assertCreated();
        $this->post("/api/v1/consultations/{$consultation->ulid}/audio", ['chunk' => $this->wav(), 'sequence' => 0])
            ->assertOk()
            ->assertJsonPath('data.duplicate', true);

        $this->assertSame(1, $consultation->segments()->count());
        Http::assertSentCount(1);
    }

    public function test_oversize_or_wrong_type_chunk_returns_422(): void
    {
        $consultation = $this->recording();

        $this->post("/api/v1/consultations/{$consultation->ulid}/audio", ['chunk' => UploadedFile::fake()->create('big.wav', 2048, 'audio/wav'), 'sequence' => 0])
            ->assertUnprocessable()
            ->assertJsonPath('errors.chunk.0', 'Audio chunks must be 1 MB or smaller (about 30 seconds). Send shorter chunks.');
        $this->post("/api/v1/consultations/{$consultation->ulid}/audio", ['chunk' => UploadedFile::fake()->create('x.mp4', 10, 'video/mp4'), 'sequence' => 0])
            ->assertUnprocessable()
            ->assertJsonPath('errors.chunk.0', 'Send 16 kHz mono WAV (PCM) or OGG/Opus audio.');
    }

    public function test_paused_session_refuses_audio_until_resumed(): void
    {
        $this->fakeAzure();
        $consultation = $this->recording();

        $this->postJson("/api/v1/consultations/{$consultation->ulid}/pause")->assertOk()->assertJsonPath('data.status', 'paused');
        $this->post("/api/v1/consultations/{$consultation->ulid}/audio", ['chunk' => $this->wav(), 'sequence' => 0])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The consultation is paused. Resume it to keep recording.');

        $this->postJson("/api/v1/consultations/{$consultation->ulid}/resume")->assertOk()->assertJsonPath('data.status', 'recording');
        $this->post("/api/v1/consultations/{$consultation->ulid}/audio", ['chunk' => $this->wav(), 'sequence' => 0])->assertCreated();
    }

    public function test_audio_is_refused_when_ai_notes_are_disabled(): void
    {
        $consultation = $this->recording();
        app(Settings::class)->set('ai', ['notes_enabled' => false]);

        $this->post("/api/v1/consultations/{$consultation->ulid}/audio", ['chunk' => $this->wav(), 'sequence' => 0])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'AI consultation notes are turned off. Type your notes instead, or ask an administrator to enable them.');
    }

    public function test_azure_failure_returns_502_so_the_app_retries(): void
    {
        Http::fake(['*' => Http::response('boom', 500)]);
        $consultation = $this->recording();

        $this->post("/api/v1/consultations/{$consultation->ulid}/audio", ['chunk' => $this->wav(), 'sequence' => 0])
            ->assertStatus(502)
            ->assertJsonPath('message', 'Transcription failed. The app will retry this audio chunk.');

        $this->assertSame(0, $consultation->segments()->count());
    }

    public function test_typed_notes_are_added_in_sequence(): void
    {
        $this->fakeAzure();
        $consultation = $this->recording();
        $this->post("/api/v1/consultations/{$consultation->ulid}/audio", ['chunk' => $this->wav(), 'sequence' => 0])->assertCreated();

        $this->postJson("/api/v1/consultations/{$consultation->ulid}/transcript", ['text' => 'Throat erythematous, no exudate.'])
            ->assertCreated()
            ->assertJsonPath('data.sequence', 1);

        $this->getJson("/api/v1/consultations/{$consultation->ulid}")
            ->assertOk()
            ->assertJsonPath('data.transcript.text', 'Fever for two days with headache. Throat erythematous, no exudate.')
            ->assertJsonPath('data.transcript.segments.1.source', 'typed');
    }

    public function test_nurse_can_view_but_not_record(): void
    {
        $consultation = $this->recording();
        $this->actingAsRole('nurse');

        $this->getJson("/api/v1/consultations/{$consultation->ulid}")->assertOk()->assertJsonPath('data.allowed_actions', []);
        $this->postJson("/api/v1/consultations/{$consultation->ulid}/transcript", ['text' => 'x'])->assertForbidden();
    }

    public function test_appointment_consultation_lookup(): void
    {
        $consultation = $this->start();

        $this->getJson("/api/v1/appointments/{$this->appointment->ulid}/consultation")->assertOk()->assertJsonPath('data.id', $consultation->ulid);
    }

    public function test_cancelling_the_appointment_cancels_the_session(): void
    {
        $consultation = $this->recording();
        $this->actingAsRole('hospital_admin');

        $this->appointment->fresh()->update(['status' => AppointmentStatus::CheckedIn]);
        $this->postJson("/api/v1/appointments/{$this->appointment->ulid}/cancel", ['reason' => 'Patient left'])->assertOk();

        $this->assertSame('cancelled', $consultation->fresh()->status->value);
    }
}
