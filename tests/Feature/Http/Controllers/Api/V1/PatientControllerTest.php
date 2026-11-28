<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Models\AuditLog;
use App\Models\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PatientControllerTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return [
            'first_name' => 'Wanjiku',
            'last_name' => 'Kamau',
            'gender' => 'female',
            'date_of_birth' => '1990-04-12',
            'phone' => '0712 345 678',
            'email' => 'wanjiku@example.com',
            'national_id' => '28765432',
            'next_of_kin_name' => 'Peter Kamau',
            'next_of_kin_phone' => '+254722000111',
            'next_of_kin_relationship' => 'Spouse',
            ...$overrides,
        ];
    }

    public function test_index_returns_401_without_token(): void
    {
        $this->getJson('/api/v1/patients')->assertUnauthorized();
    }

    public function test_patient_role_cannot_list_patients_403(): void
    {
        $this->actingAsRole('patient');

        $this->getJson('/api/v1/patients')->assertForbidden();
    }

    public function test_store_registers_patient_with_hospital_number_and_normalized_phones(): void
    {
        $receptionist = $this->actingAsRole('receptionist');

        $response = $this->postJson('/api/v1/patients', $this->payload())
            ->assertCreated()
            ->assertJsonPath('message', 'Patient record created. Complete registration (KYC) before check-in.')
            ->assertJsonPath('data.registration_status', 'provisional')
            ->assertJsonPath('data.full_name', 'Wanjiku Kamau')
            ->assertJsonPath('data.phone', '254712345678')
            ->assertJsonPath('data.next_of_kin.phone', '254722000111')
            ->assertJsonPath('data.source', 'staff')
            ->assertJsonPath('data.has_portal_account', false);

        $patient = Patient::query()->where('ulid', $response->json('data.id'))->sole();
        $this->assertSame(sprintf('GNH-%06d', $patient->id), $response->json('data.patient_no'));
        $this->assertSame($receptionist->id, $patient->registered_by);
    }

    public function test_store_with_empty_payload_returns_422_for_required_fields(): void
    {
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/patients', [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.first_name.0', 'The first name field is required.')
            ->assertJsonPath('errors.last_name.0', 'The last name field is required.')
            ->assertJsonPath('errors.phone.0', 'The phone field is required.');
    }

    public function test_store_rejects_non_kenyan_phone_with_422(): void
    {
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/patients', $this->payload(['phone' => '0201234567']))
            ->assertUnprocessable()
            ->assertJsonPath('errors.phone.0', 'The phone must be a valid Kenyan mobile number, e.g. 0712345678.');
    }

    public function test_store_rejects_future_date_of_birth_with_422(): void
    {
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/patients', $this->payload(['date_of_birth' => now()->addDay()->toDateString()]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_of_birth']);
    }

    public function test_store_duplicate_returns_409_with_existing_patient(): void
    {
        $this->actingAsRole('receptionist');
        $existing = Patient::factory()->create(['first_name' => 'Wanjiku', 'phone' => '254712345678', 'date_of_birth' => '1990-04-12']);

        $this->postJson('/api/v1/patients', $this->payload(['first_name' => 'WANJIKU ']))
            ->assertStatus(409)
            ->assertJsonPath('errors.existing_patient_id.0', $existing->ulid)
            ->assertJsonPath('errors.existing_patient_no.0', $existing->patient_no);

        $this->assertSame(1, Patient::count());
    }

    public function test_store_allows_siblings_sharing_a_parent_phone(): void
    {
        $this->actingAsRole('receptionist');
        Patient::factory()->create(['first_name' => 'Amani', 'phone' => '254712345678', 'date_of_birth' => '2018-01-01']);

        $this->postJson('/api/v1/patients', $this->payload(['first_name' => 'Baraka', 'date_of_birth' => '2020-06-01']))->assertCreated();
    }

    public function test_store_ignores_portal_link_and_source_tampering(): void
    {
        $this->actingAsRole('receptionist');

        $response = $this->postJson('/api/v1/patients', $this->payload(['user_id' => 1, 'source' => 'public']))
            ->assertUnprocessable();

        $response->assertJsonValidationErrors(['source']);
        $this->assertSame(0, Patient::count());
    }

    public function test_index_searches_by_name_phone_number_and_patient_no(): void
    {
        $this->actingAsRole('receptionist');
        $target = Patient::factory()->create(['first_name' => 'Achieng', 'last_name' => 'Otieno', 'phone' => '254733111222']);
        Patient::factory()->count(3)->create();

        foreach (['otien', '0733 111 222', $target->patient_no] as $query) {
            $this->getJson('/api/v1/patients?q='.urlencode($query))
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $target->ulid);
        }
    }

    public function test_legacy_national_id_field_is_stored_as_identification(): void
    {
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/patients', $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.identification', ['type' => 'national_id', 'number' => '28765432'])
            ->assertJsonPath('data.national_id', '28765432');
    }

    public function test_birth_certificate_identification_is_accepted(): void
    {
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/patients', $this->payload(['national_id' => null, 'identification_type' => 'birth_certificate', 'identification_number' => 'BC123456']))
            ->assertCreated()
            ->assertJsonPath('data.identification.type', 'birth_certificate')
            ->assertJsonPath('data.national_id', null);
    }

    public function test_identification_number_without_type_returns_422(): void
    {
        $this->actingAsRole('receptionist');

        $this->postJson('/api/v1/patients', $this->payload(['national_id' => null, 'identification_number' => 'X1']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['identification_type']);
    }

    public function test_index_rejects_unknown_sort_with_422(): void
    {
        $this->actingAsRole('receptionist');

        $this->getJson('/api/v1/patients?sort=national_id')->assertUnprocessable()->assertJsonValidationErrors(['sort']);
    }

    public function test_show_returns_patient_with_age(): void
    {
        $this->actingAsRole('doctor');
        $this->travelTo('2026-11-28');
        $patient = Patient::factory()->create(['date_of_birth' => '1990-04-12']);

        $this->getJson("/api/v1/patients/{$patient->ulid}")
            ->assertOk()
            ->assertJsonPath('data.age', 36)
            ->assertJsonMissingPath('data.user_id');
    }

    public function test_patient_user_cannot_view_another_patient_403(): void
    {
        $user = $this->actingAsRole('patient');
        Patient::factory()->forUser($user)->create();
        $other = Patient::factory()->create();

        $this->getJson("/api/v1/patients/{$other->ulid}")->assertForbidden();
    }

    public function test_patient_user_can_view_own_record_through_staff_endpoint(): void
    {
        $user = $this->actingAsRole('patient');
        $own = Patient::factory()->forUser($user)->create();

        $this->getJson("/api/v1/patients/{$own->ulid}")->assertOk()->assertJsonPath('data.has_portal_account', true);
    }

    public function test_update_changes_fields_and_audits_with_national_id_redacted(): void
    {
        $this->actingAsRole('nurse');
        $patient = Patient::factory()->create(['identification_number' => '11111111', 'address' => 'Old']);

        $this->patchJson("/api/v1/patients/{$patient->ulid}", ['national_id' => '22222222', 'address' => 'Nakuru'])
            ->assertOk()
            ->assertJsonPath('data.address', 'Nakuru');

        $log = AuditLog::query()->where('auditable_type', 'patient')->where('event', 'updated')->sole();
        $this->assertSame('Nakuru', $log->new_values['address']);
        $this->assertSame('[redacted]', $log->new_values['identification_number']);
        $this->assertSame('[redacted]', $log->old_values['identification_number']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rolesThatCannotDelete(): array
    {
        return ['doctor' => ['doctor'], 'nurse' => ['nurse'], 'receptionist' => ['receptionist']];
    }

    #[DataProvider('rolesThatCannotDelete')]
    public function test_clinical_and_front_desk_staff_cannot_delete_403(string $role): void
    {
        $this->actingAsRole($role);
        $patient = Patient::factory()->create();

        $this->deleteJson("/api/v1/patients/{$patient->ulid}")->assertForbidden();
    }

    public function test_hospital_admin_archives_patient_with_soft_delete(): void
    {
        $this->actingAsRole('hospital_admin');
        $patient = Patient::factory()->create();

        $this->deleteJson("/api/v1/patients/{$patient->ulid}")->assertOk()->assertJsonPath('message', 'Patient record archived.');

        $this->assertSoftDeleted($patient);
    }
}
