<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Patient;
use App\Models\PatientCoverage;
use App\Models\PatientTag;
use App\Models\Payment;
use App\Models\Practitioner;
use App\Models\TagAssignment;
use App\Models\Visit;
use App\Services\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-30 08:00'));
    }

    /**
     * @return array<string, mixed>
     */
    private function kyc(array $overrides = []): array
    {
        return [
            'method' => 'manual',
            'first_name' => 'Amina', 'last_name' => 'Odhiambo', 'gender' => 'female', 'date_of_birth' => '1994-07-21',
            'phone' => '0712345678', 'county' => 'Nairobi', 'sub_county' => 'Westlands',
            'identification_type' => 'national_id', 'identification_number' => '31234567',
            'next_of_kin_name' => 'Otieno Odhiambo', 'next_of_kin_phone' => '0722000111', 'next_of_kin_relationship' => 'Spouse',
            ...$overrides,
        ];
    }

    private function shaVerifiedRequestId(string $idNumber = '12345678'): string
    {
        $requestId = $this->postJson('/api/v1/registration/sha/consent', ['identification_type' => 'national_id', 'identification_number' => $idNumber])
            ->assertOk()->json('data.request_id');
        $this->postJson('/api/v1/registration/sha/verify', ['request_id' => $requestId, 'otp' => '123456'])->assertOk();

        return $requestId;
    }

    public function test_queue_lists_todays_appointments_of_provisional_patients(): void
    {
        $this->actingAsRole('receptionist');
        $practitioner = Practitioner::factory()->create();
        $waiting = Appointment::factory()->for($practitioner)->for(Patient::factory()->provisional())->at('2026-11-30 09:00')->create();
        Appointment::factory()->for($practitioner)->at('2026-11-30 10:00')->create();
        Appointment::factory()->for($practitioner)->for(Patient::factory()->provisional())->at('2026-12-01 09:00')->create();
        Appointment::factory()->for($practitioner)->for(Patient::factory()->provisional())->status(AppointmentStatus::Cancelled)->at('2026-11-30 11:00')->create();

        $this->getJson('/api/v1/registration/queue')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $waiting->ulid)
            ->assertJsonPath('data.0.patient.registration_status', 'provisional')
            ->assertJsonPath('data.0.allowed_actions.0', 'register');
    }

    public function test_search_ranks_matches_and_excludes_the_patient_itself(): void
    {
        $this->actingAsRole('receptionist');
        $provisional = Patient::factory()->provisional()->create(['first_name' => 'Amina', 'last_name' => 'Odiambo', 'phone' => '254712345678', 'date_of_birth' => '1994-07-21']);
        $sameIdAndName = Patient::factory()->create(['first_name' => 'Amina', 'last_name' => 'Odhiambo', 'phone' => '254799000000', 'date_of_birth' => '1994-07-21', 'identification_number' => '31234567']);
        $samePhoneDob = Patient::factory()->create(['first_name' => 'Mercy', 'last_name' => 'Wanjiru', 'phone' => '254712345678', 'date_of_birth' => '1994-07-21']);
        Patient::factory()->create(['first_name' => 'Unrelated', 'date_of_birth' => '1994-07-21']);

        $response = $this->postJson('/api/v1/registration/search', ['patient_id' => $provisional->ulid, 'identification_number' => '31234567'])
            ->assertOk()
            ->assertJsonPath('message', '2 possible match(es) found.')
            ->assertJsonPath('data.0.patient.id', $sameIdAndName->ulid)
            ->assertJsonPath('data.0.match_score', 100)
            ->assertJsonPath('data.1.patient.id', $samePhoneDob->ulid)
            ->assertJsonPath('data.1.match_score', 75);

        $this->assertSame(['Same identification number', 'Similar name and same date of birth'], $response->json('data.0.reasons'));
    }

    public function test_search_without_any_strong_detail_returns_422(): void
    {
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/registration/search', ['first_name' => 'Amina'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Provide a phone number, date of birth or identification number to search with.');
    }

    public function test_search_with_no_matches_says_so(): void
    {
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/registration/search', ['phone' => '0700000001'])
            ->assertOk()
            ->assertJsonPath('message', 'No existing records found.')
            ->assertJsonPath('data', []);
    }

    public function test_sha_consent_and_verify_return_member_for_prefill(): void
    {
        $this->actingAsRole('receptionist');

        $consent = $this->postJson('/api/v1/registration/sha/consent', ['identification_type' => 'national_id', 'identification_number' => '12345678'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['request_id', 'masked_phone', 'expires_at']]);

        $this->postJson('/api/v1/registration/sha/verify', ['request_id' => $consent->json('data.request_id'), 'otp' => '123456'])
            ->assertOk()
            ->assertJsonPath('message', 'SHA member verified. Review the details and complete registration.')
            ->assertJsonPath('data.member.identification.number', '12345678')
            ->assertJsonPath('data.member.membership.status', 'active');

        $lookup = AuditLog::query()->where('event', 'sha_lookup')->sole();
        $this->assertSame('••••5678', $lookup->new_values['identification']);
        $this->assertStringNotContainsString('12345678', json_encode(AuditLog::query()->get()->toArray()));
    }

    public function test_sha_consent_for_id_already_on_file_points_to_existing_patient(): void
    {
        $this->actingAsRole('receptionist');
        $existing = Patient::factory()->create(['identification_number' => '12345678']);

        $this->postJson('/api/v1/registration/sha/consent', ['identification_type' => 'national_id', 'identification_number' => '12345678'])
            ->assertOk()
            ->assertJsonPath('data.existing_patient.id', $existing->ulid)
            ->assertJsonMissingPath('data.request_id');
    }

    public function test_sha_not_found_and_outage_errors(): void
    {
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/registration/sha/consent', ['identification_type' => 'national_id', 'identification_number' => '12345670'])
            ->assertNotFound()
            ->assertJsonPath('message', 'No SHA member was found with this National ID. Register the patient manually.');
        $this->postJson('/api/v1/registration/sha/consent', ['identification_type' => 'national_id', 'identification_number' => '00000000'])
            ->assertStatus(503);
    }

    public function test_wrong_otp_returns_422(): void
    {
        $this->actingAsRole('receptionist');
        $requestId = $this->postJson('/api/v1/registration/sha/consent', ['identification_type' => 'national_id', 'identification_number' => '12345678'])->json('data.request_id');

        $this->postJson('/api/v1/registration/sha/verify', ['request_id' => $requestId, 'otp' => '999999'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Incorrect code. 2 attempt(s) left.');
    }

    public function test_register_from_sha_overrides_demographics_and_saves_coverage(): void
    {
        $receptionist = $this->actingAsRole('receptionist');
        $patient = Patient::factory()->provisional()->create(['first_name' => 'Typo', 'phone' => '254711111111']);
        $requestId = $this->shaVerifiedRequestId('12345678');

        $response = $this->postJson("/api/v1/patients/{$patient->ulid}/register", [
            'method' => 'sha', 'sha_request_id' => $requestId,
            'next_of_kin_name' => 'Jane Doe', 'next_of_kin_phone' => '0722000111', 'first_name' => 'Ignored',
        ])->assertOk()
            ->assertJsonPath('message', "Patient {$patient->patient_no} registered.")
            ->assertJsonPath('data.registration_status', 'registered')
            ->assertJsonPath('data.identification', ['type' => 'national_id', 'number' => '12345678'])
            ->assertJsonPath('data.phone', '254711111111')
            ->assertJsonPath('data.coverages.0.provider', 'sha')
            ->assertJsonPath('data.coverages.0.status', 'active');

        $this->assertNotSame('Ignored', $response->json('data.first_name'));
        $this->assertSame($receptionist->id, $patient->fresh()->registered_by_user_id);
        $this->assertSame('sha', AuditLog::query()->where('event', 'patient_registered')->sole()->new_values['method']);
    }

    public function test_sha_verification_is_single_use(): void
    {
        $this->actingAsRole('receptionist');
        $requestId = $this->shaVerifiedRequestId();
        $payload = ['method' => 'sha', 'sha_request_id' => $requestId, 'next_of_kin_name' => 'Jane', 'next_of_kin_phone' => '0722000111'];

        $this->postJson('/api/v1/patients/'.Patient::factory()->provisional()->create()->ulid.'/register', $payload)->assertOk();
        $this->postJson('/api/v1/patients/'.Patient::factory()->provisional()->create()->ulid.'/register', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The SHA verification has expired or was not completed. Verify the patient on SHA again.');
    }

    public function test_manual_registration_requires_full_kyc(): void
    {
        $this->actingAsRole('receptionist');
        $patient = Patient::factory()->provisional()->create();

        $this->postJson("/api/v1/patients/{$patient->ulid}/register", ['method' => 'manual'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['first_name', 'last_name', 'gender', 'date_of_birth', 'phone', 'county', 'next_of_kin_name', 'next_of_kin_phone']);
    }

    public function test_adult_without_identification_returns_422(): void
    {
        $this->actingAsRole('receptionist');
        $patient = Patient::factory()->provisional()->create();

        $this->postJson("/api/v1/patients/{$patient->ulid}/register", $this->kyc(['identification_type' => null, 'identification_number' => null]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.identification_number.0', 'Patients aged 18 and over must provide an identification document.');
    }

    public function test_child_can_be_registered_without_identification(): void
    {
        $this->actingAsRole('receptionist');
        $patient = Patient::factory()->provisional()->create();

        $this->postJson("/api/v1/patients/{$patient->ulid}/register", $this->kyc(['date_of_birth' => '2019-03-01', 'identification_type' => null, 'identification_number' => null]))
            ->assertOk()
            ->assertJsonPath('data.registration_status', 'registered');
    }

    public function test_manual_registration_saves_kyc(): void
    {
        $this->actingAsRole('nurse');
        $patient = Patient::factory()->provisional()->create();

        $this->postJson("/api/v1/patients/{$patient->ulid}/register", $this->kyc(['occupation' => 'Teacher', 'marital_status' => 'married']))
            ->assertOk()
            ->assertJsonPath('data.county', 'Nairobi')
            ->assertJsonPath('data.occupation', 'Teacher')
            ->assertJsonPath('data.next_of_kin.phone', '254722000111')
            ->assertJsonPath('data.coverages', []);
    }

    public function test_identification_used_by_another_patient_returns_409(): void
    {
        $this->actingAsRole('receptionist');
        $existing = Patient::factory()->create(['identification_number' => '31234567']);
        $patient = Patient::factory()->provisional()->create();

        $this->postJson("/api/v1/patients/{$patient->ulid}/register", $this->kyc())
            ->assertStatus(409)
            ->assertJsonPath('message', "Patient {$existing->patient_no} is already registered with this identification. Merge this record into it instead.");
    }

    public function test_registering_twice_returns_422(): void
    {
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/patients/'.Patient::factory()->create()->ulid.'/register', $this->kyc())
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This patient is already registered. Use the patient profile to update details.');
    }

    public function test_walk_in_can_be_registered_in_one_step(): void
    {
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/patients', [...collect($this->kyc())->except('method')->all(), 'complete_registration' => true])
            ->assertCreated()
            ->assertJsonPath('data.registration_status', 'registered');
    }

    public function test_check_in_is_blocked_until_registered(): void
    {
        $this->actingAsRole('receptionist');
        $patient = Patient::factory()->provisional()->create();
        $appointment = Appointment::factory()->for(Practitioner::factory())->for($patient)->at('2026-11-30 09:00')->create();

        $this->getJson("/api/v1/appointments/{$appointment->ulid}")->assertJsonPath('data.allowed_actions', ['register', 'reschedule', 'cancel']);
        $this->postJson("/api/v1/appointments/{$appointment->ulid}/check-in")
            ->assertUnprocessable()
            ->assertJsonPath('message', "Complete the patient's registration before check-in.");

        $this->postJson("/api/v1/patients/{$patient->ulid}/register", $this->kyc())->assertOk();

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/check-in")->assertOk();
    }

    public function test_check_in_gate_can_be_turned_off(): void
    {
        app(Settings::class)->set('registration', ['require_before_check_in' => false]);
        $this->actingAsRole('receptionist');
        $appointment = Appointment::factory()->for(Practitioner::factory())->for(Patient::factory()->provisional())->at('2026-11-30 09:00')->create();

        $this->postJson("/api/v1/appointments/{$appointment->ulid}/check-in")->assertOk();
    }

    public function test_merge_moves_everything_and_archives_the_duplicate(): void
    {
        $this->actingAsRole('receptionist');
        $target = Patient::factory()->create(['email' => null]);
        $source = Patient::factory()->provisional()->create(['email' => 'amina@example.com']);
        $appointment = Appointment::factory()->for(Practitioner::factory())->for($source)->create();
        $visit = Visit::factory()->for($source)->create();
        $tag = PatientTag::factory()->create();
        TagAssignment::query()->create(['patient_tag_id' => $tag->id, 'patient_id' => $source->id, 'visit_id' => $visit->id, 'assigned_at' => now()]);
        Payment::factory()->for($appointment)->create();
        PatientCoverage::factory()->for($source)->create();

        $this->postJson("/api/v1/patients/{$source->ulid}/merge", ['into_patient_id' => $target->ulid])
            ->assertOk()
            ->assertJsonPath('message', "Record merged into {$target->patient_no}.")
            ->assertJsonPath('data.email', 'amina@example.com')
            ->assertJsonCount(1, 'data.coverages');

        $this->assertSame($target->id, $appointment->fresh()->patient_id);
        $this->assertSame($target->id, $visit->fresh()->patient_id);
        $this->assertSame($target->id, TagAssignment::query()->sole()->patient_id);
        $this->assertSame($target->id, Payment::query()->sole()->patient_id);
        $this->assertSoftDeleted($source);
        $this->assertSame($target->id, Patient::withTrashed()->find($source->id)->merged_into_id);
        $this->assertSame(2, AuditLog::query()->where('event', 'patient_merged')->count());
    }

    public function test_cannot_merge_a_registered_record_or_into_itself(): void
    {
        $this->actingAsRole('receptionist');
        $registered = Patient::factory()->create();
        $provisional = Patient::factory()->provisional()->create();

        $this->postJson("/api/v1/patients/{$registered->ulid}/merge", ['into_patient_id' => $provisional->ulid])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Only provisional records can be merged into another patient.');
        $this->postJson("/api/v1/patients/{$provisional->ulid}/merge", ['into_patient_id' => $provisional->ulid])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'A patient cannot be merged into itself.');
    }

    public function test_cannot_merge_into_an_archived_record(): void
    {
        $this->actingAsRole('receptionist');
        $archived = Patient::factory()->create();
        $archived->delete();

        $this->postJson('/api/v1/patients/'.Patient::factory()->provisional()->create()->ulid.'/merge', ['into_patient_id' => $archived->ulid])
            ->assertUnprocessable()
            ->assertJsonPath('message', "The target record is archived. Choose the patient's active record.");
    }

    public function test_both_records_with_active_visits_returns_409(): void
    {
        $this->actingAsRole('receptionist');
        $target = Visit::factory()->create()->patient;
        $source = Visit::factory()->for(Patient::factory()->provisional())->create()->patient;

        $this->postJson("/api/v1/patients/{$source->ulid}/merge", ['into_patient_id' => $target->ulid])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Both records have an active visit. Check one of them out before merging.');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function forbidden(): array
    {
        return [
            'doctor registers' => ['doctor', 'register'],
            'nurse merges' => ['nurse', 'merge'],
            'accountant searches' => ['accountant', 'search'],
            'patient looks up sha' => ['patient', 'sha'],
        ];
    }

    #[DataProvider('forbidden')]
    public function test_roles_without_registration_permissions_get_403(string $role, string $action): void
    {
        $this->actingAsRole($role);
        $patient = Patient::factory()->provisional()->create();

        [$url, $payload] = match ($action) {
            'register' => ["/api/v1/patients/{$patient->ulid}/register", $this->kyc()],
            'merge' => ["/api/v1/patients/{$patient->ulid}/merge", ['into_patient_id' => Patient::factory()->create()->ulid]],
            'search' => ['/api/v1/registration/search', ['phone' => '0712345678']],
            'sha' => ['/api/v1/registration/sha/consent', ['identification_type' => 'national_id', 'identification_number' => '12345678']],
        };

        $this->postJson($url, $payload)->assertForbidden();
    }
}
