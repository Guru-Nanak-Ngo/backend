<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\AppointmentStatus;
use App\Enums\TagStatus;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\PatientTag;
use App\Models\Practitioner;
use App\Models\TagAssignment;
use App\Models\Visit;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PatientTagControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-30 08:00'));
    }

    private function pairedTag(?Visit $visit = null): PatientTag
    {
        $visit ??= Visit::factory()->create();
        $tag = PatientTag::factory()->withRfid('04A1B2C3D4E5F6')->create(['status' => TagStatus::Assigned]);
        $assignment = TagAssignment::query()->create([
            'patient_tag_id' => $tag->id, 'patient_id' => $visit->patient_id, 'visit_id' => $visit->id, 'assigned_at' => now(),
        ]);
        $tag->update(['current_assignment_id' => $assignment->id]);

        return $tag->refresh();
    }

    public function test_receptionist_generates_printable_batch(): void
    {
        $this->actingAsRole('receptionist');

        $response = $this->postJson('/api/v1/tags/batch', ['count' => 3, 'label' => 'Wristbands A'])
            ->assertCreated()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.status', 'available');

        $codes = collect($response->json('data'))->pluck('code')->all();
        $first = (int) substr($codes[0], -6);
        $this->assertSame(array_map(fn (int $n) => sprintf('GNH-TAG-%06d', $n), range($first, $first + 2)), $codes);
        $this->assertSame($codes[0], $response->json('data.0.qr_payload'));
        $this->assertSame("3 tags generated ({$codes[0]} – {$codes[2]}).", $response->json('message'));
    }

    public function test_batch_over_200_returns_422(): void
    {
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/tags/batch', ['count' => 500])->assertUnprocessable()->assertJsonValidationErrors(['count']);
    }

    public function test_register_rfid_card_normalizes_uid(): void
    {
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/tags', ['rfid_uid' => '04:a1:b2:c3:d4:e5:f6', 'label' => 'Cards'])
            ->assertCreated()
            ->assertJsonPath('data.rfid_uid', '04A1B2C3D4E5F6')
            ->assertJsonPath('data.has_rfid', true);
    }

    public function test_duplicate_rfid_uid_returns_422(): void
    {
        $this->actingAsRole('receptionist');
        PatientTag::factory()->withRfid('04A1B2C3D4E5F6')->create();

        $this->postJson('/api/v1/tags', ['rfid_uid' => '04-A1-B2-C3-D4-E5-F6'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.rfid_uid.0', 'This RFID chip is already registered to another tag.');
    }

    public function test_invalid_rfid_uid_returns_422(): void
    {
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/tags', ['rfid_uid' => 'not-hex!'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.rfid_uid.0', 'The RFID UID must be 4–32 hexadecimal characters (separators allowed).');
    }

    public function test_link_rfid_chip_to_existing_qr_wristband(): void
    {
        $this->actingAsRole('receptionist');
        $tag = PatientTag::factory()->create(['id' => 1]);

        $this->patchJson("/api/v1/tags/{$tag->ulid}", ['rfid_uid' => 'a1b2c3d4'])
            ->assertOk()
            ->assertJsonPath('data.rfid_uid', 'A1B2C3D4');
    }

    public function test_pair_by_scanning_qr_to_active_visit(): void
    {
        $nurse = $this->actingAsRole('nurse');
        $visit = Visit::factory()->create();
        PatientTag::factory()->create(['id' => 1]);

        $this->postJson('/api/v1/tags/pair', ['value' => 'gnh-tag-1', 'visit_id' => $visit->ulid])
            ->assertOk()
            ->assertJsonPath('message', "Tag GNH-TAG-000001 paired to {$visit->patient->patient_no}.")
            ->assertJsonPath('data.status', 'assigned')
            ->assertJsonPath('data.paired_to.patient.id', $visit->patient->ulid)
            ->assertJsonPath('data.paired_to.visit.visit_no', $visit->fresh()->visit_no);

        $this->assertSame($nurse->id, TagAssignment::query()->sole()->assigned_by);
        $this->assertSame(1, AuditLog::query()->where('event', 'tag_paired')->count());
    }

    public function test_pair_by_patient_uses_their_active_visit(): void
    {
        $this->actingAsRole('nurse');
        $visit = Visit::factory()->create();
        PatientTag::factory()->withRfid('A1B2C3D4')->create();

        $this->postJson('/api/v1/tags/pair', ['value' => 'a1:b2:c3:d4', 'patient_id' => $visit->patient->ulid])->assertOk();

        $this->assertSame($visit->id, TagAssignment::query()->sole()->visit_id);
    }

    public function test_pair_without_active_visit_returns_422_unless_open_visit(): void
    {
        $this->actingAsRole('receptionist');
        $patient = Patient::factory()->create();
        PatientTag::factory()->create(['id' => 1]);

        $this->postJson('/api/v1/tags/pair', ['value' => 'GNH-TAG-000001', 'patient_id' => $patient->ulid])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The patient has no active visit. Check them in or open a visit first (or send open_visit=true).');

        $this->postJson('/api/v1/tags/pair', ['value' => 'GNH-TAG-000001', 'patient_id' => $patient->ulid, 'open_visit' => true])->assertOk();
        $this->assertSame(1, Visit::query()->active()->where('patient_id', $patient->id)->count());
    }

    public function test_pairing_a_tag_worn_by_someone_else_returns_409(): void
    {
        $this->actingAsRole('nurse');
        $tag = $this->pairedTag();
        $other = Visit::factory()->create();

        $this->postJson('/api/v1/tags/pair', ['value' => $tag->code, 'visit_id' => $other->ulid])
            ->assertStatus(409)
            ->assertJsonPath('message', "This tag is already paired to {$tag->currentAssignment->patient->patient_no}. Release it first.");
    }

    public function test_pairing_the_same_tag_again_is_idempotent(): void
    {
        $this->actingAsRole('nurse');
        $tag = $this->pairedTag();

        $this->postJson('/api/v1/tags/pair', ['value' => $tag->code, 'visit_id' => $tag->currentAssignment->visit->ulid])->assertOk();

        $this->assertSame(1, TagAssignment::count());
    }

    public function test_second_tag_for_patient_needs_replace_flag(): void
    {
        $this->actingAsRole('nurse');
        $old = $this->pairedTag();
        $visit = $old->currentAssignment->visit;
        $new = PatientTag::factory()->create()->refresh();

        $this->postJson('/api/v1/tags/pair', ['value' => $new->code, 'visit_id' => $visit->ulid])
            ->assertStatus(409)
            ->assertJsonPath('message', "This patient already wears tag {$old->code}. Send replace=true to swap it.");

        $this->postJson('/api/v1/tags/pair', ['value' => $new->code, 'visit_id' => $visit->ulid, 'replace' => true])->assertOk();

        $this->assertSame(TagStatus::Available, $old->fresh()->status);
        $this->assertSame('replaced', $old->assignments()->sole()->release_reason->value);
    }

    public function test_lost_tag_cannot_be_paired_422(): void
    {
        $this->actingAsRole('nurse');
        $tag = PatientTag::factory()->lost()->create()->refresh();

        $this->postJson('/api/v1/tags/pair', ['value' => $tag->code, 'visit_id' => Visit::factory()->create()->ulid])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This tag is marked lost and cannot be paired.');
    }

    public function test_pairing_to_checked_out_visit_returns_422(): void
    {
        $this->actingAsRole('nurse');
        PatientTag::factory()->create(['id' => 1]);

        $this->postJson('/api/v1/tags/pair', ['value' => 'GNH-TAG-000001', 'visit_id' => Visit::factory()->checkedOut()->create()->ulid])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The visit must be an active visit of this patient.');
    }

    public function test_unknown_tag_returns_404(): void
    {
        $this->actingAsRole('nurse');

        $this->postJson('/api/v1/tags/scan', ['value' => 'GNH-TAG-424242'])
            ->assertNotFound()
            ->assertJsonPath('message', 'This tag is not registered.');
    }

    public function test_scan_by_rfid_identifies_patient_with_visit_and_todays_appointments(): void
    {
        $doctor = $this->actingAsRole('doctor');
        $practitioner = Practitioner::factory()->create();
        $appointment = Appointment::factory()->for($practitioner)->status(AppointmentStatus::CheckedIn)->at('2026-11-30 09:00')->create(['queue_number' => 4]);
        Appointment::factory()->for($practitioner)->for($appointment->patient)->status(AppointmentStatus::Cancelled)->at('2026-11-30 11:00')->create();
        $visit = Visit::factory()->for($appointment->patient)->create(['appointment_id' => $appointment->id, 'location' => 'Triage']);
        $tag = $this->pairedTag($visit);

        $this->postJson('/api/v1/tags/scan', ['value' => '04:a1:b2:c3:d4:e5:f6', 'purpose' => 'consultation'])
            ->assertOk()
            ->assertJsonPath('message', 'Patient identified.')
            ->assertJsonPath('data.tag.code', $tag->code)
            ->assertJsonPath('data.patient.patient_no', $appointment->patient->patient_no)
            ->assertJsonPath('data.visit.location', 'Triage')
            ->assertJsonPath('data.visit.active_tags.0.code', $tag->code)
            ->assertJsonCount(1, 'data.appointments_today')
            ->assertJsonPath('data.appointments_today.0.queue_number', 4)
            ->assertJsonPath('data.alerts', []);

        $log = AuditLog::query()->where('event', 'viewed')->sole();
        $this->assertSame($doctor->id, $log->user_id);
        $this->assertEquals(['via' => 'tag_scan', 'tag' => $tag->code, 'purpose' => 'consultation'], $log->new_values);
    }

    public function test_scan_of_unpaired_tag_returns_alert_without_patient(): void
    {
        $this->actingAsRole('nurse');
        PatientTag::factory()->create(['id' => 1]);

        $this->postJson('/api/v1/tags/scan', ['value' => 'GNH-TAG-000001'])
            ->assertOk()
            ->assertJsonPath('message', 'Tag found.')
            ->assertJsonPath('data.patient', null)
            ->assertJsonPath('data.alerts.0.message', 'This tag is not paired to a patient.');
    }

    public function test_scan_of_lost_tag_warns_staff(): void
    {
        $this->actingAsRole('nurse');
        PatientTag::factory()->lost()->create(['id' => 1]);

        $this->postJson('/api/v1/tags/scan', ['value' => 'GNH-TAG-000001'])
            ->assertOk()
            ->assertJsonPath('data.alerts.0.level', 'danger');
    }

    public function test_checkout_releases_tag_automatically(): void
    {
        $this->actingAsRole('receptionist');
        $tag = $this->pairedTag();
        $visit = $tag->currentAssignment->visit;

        $this->postJson("/api/v1/visits/{$visit->ulid}/checkout")->assertOk()->assertJsonPath('data.active_tags', []);

        $tag->refresh();
        $this->assertSame(TagStatus::Available, $tag->status);
        $this->assertNull($tag->current_assignment_id);
        $this->assertSame('checkout', $tag->assignments()->sole()->release_reason->value);
        $this->postJson('/api/v1/tags/scan', ['value' => $tag->code])->assertJsonPath('data.patient', null);
    }

    public function test_full_journey_check_in_pair_scan_checkout_reuse(): void
    {
        $this->actingAsRole('receptionist');
        $appointment = Appointment::factory()->for(Practitioner::factory())->at('2026-11-30 09:00')->create();
        $tag = PatientTag::factory()->create()->refresh();

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/check-in")->assertOk();
        $this->postJson('/api/v1/tags/pair', ['value' => $tag->code, 'patient_id' => $appointment->patient->ulid])->assertOk();
        $this->postJson('/api/v1/tags/scan', ['value' => $tag->code])->assertJsonPath('data.patient.id', $appointment->patient->ulid);
        $this->postJson('/api/v1/visits/'.Visit::query()->sole()->ulid.'/checkout')->assertOk();

        $next = Visit::factory()->create();
        $this->postJson('/api/v1/tags/pair', ['value' => $tag->code, 'visit_id' => $next->ulid])->assertOk();
        $this->assertSame(2, $tag->assignments()->count());
    }

    public function test_manual_release(): void
    {
        $this->actingAsRole('nurse');
        $tag = $this->pairedTag();

        $this->postJson("/api/v1/tags/{$tag->ulid}/release", ['note' => 'Band damaged'])->assertOk()->assertJsonPath('data.paired_to', null);
        $this->postJson("/api/v1/tags/{$tag->ulid}/release")->assertUnprocessable()->assertJsonPath('message', 'This tag is not paired to a patient.');
    }

    public function test_marking_lost_releases_assignment(): void
    {
        $this->actingAsRole('nurse');
        $tag = $this->pairedTag();

        $this->postJson("/api/v1/tags/{$tag->ulid}/lost")->assertOk()->assertJsonPath('data.status', 'lost');

        $this->assertSame('lost', $tag->assignments()->sole()->release_reason->value);
    }

    public function test_show_includes_assignment_history(): void
    {
        $this->actingAsRole('receptionist');
        $tag = $this->pairedTag();

        $this->getJson("/api/v1/tags/{$tag->ulid}")->assertOk()->assertJsonCount(1, 'data.history');
    }

    public function test_index_filters_and_counts_by_status(): void
    {
        $this->actingAsRole('receptionist');
        PatientTag::factory()->count(2)->create();
        PatientTag::factory()->lost()->create();

        $this->getJson('/api/v1/tags?status=available')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.counts.available', 2)
            ->assertJsonPath('meta.counts.lost', 1);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function forbidden(): array
    {
        return [
            'doctor generates' => ['doctor', 'batch'],
            'nurse generates' => ['nurse', 'batch'],
            'doctor pairs' => ['doctor', 'pair'],
            'accountant scans' => ['accountant', 'scan'],
            'patient scans' => ['patient', 'scan'],
        ];
    }

    #[DataProvider('forbidden')]
    public function test_roles_without_tag_permission_get_403(string $role, string $action): void
    {
        $this->actingAsRole($role);
        PatientTag::factory()->create(['id' => 1]);

        $this->postJson("/api/v1/tags/{$action}", ['value' => 'GNH-TAG-000001', 'count' => 1, 'visit_id' => Visit::factory()->create()->ulid])->assertForbidden();
    }

    public function test_scan_is_rate_limited_429(): void
    {
        $this->actingAsRole('nurse');
        PatientTag::factory()->create(['id' => 1]);

        for ($i = 0; $i < 120; $i++) {
            $this->postJson('/api/v1/tags/scan', ['value' => 'GNH-TAG-000001']);
        }

        $this->postJson('/api/v1/tags/scan', ['value' => 'GNH-TAG-000001'])->assertTooManyRequests();
    }
}
