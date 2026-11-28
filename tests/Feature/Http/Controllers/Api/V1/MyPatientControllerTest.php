<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Models\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MyPatientControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_the_linked_patient_record(): void
    {
        $user = $this->actingAsRole('patient');
        $patient = Patient::factory()->forUser($user)->create();

        $this->getJson('/api/v1/me/patient')->assertOk()->assertJsonPath('data.id', $patient->ulid);
    }

    public function test_returns_404_when_no_record_is_linked(): void
    {
        $this->actingAsRole('patient');

        $this->getJson('/api/v1/me/patient')
            ->assertNotFound()
            ->assertJsonPath('message', 'No patient record is linked to this account.');
    }

    public function test_patient_updates_contact_details(): void
    {
        $user = $this->actingAsRole('patient');
        $patient = Patient::factory()->forUser($user)->create();

        $this->patchJson('/api/v1/me/patient', ['phone' => '0799000111', 'address' => 'Kisumu'])
            ->assertOk()
            ->assertJsonPath('data.phone', '254799000111');

        $this->assertSame('Kisumu', $patient->fresh()->address);
    }

    public function test_patient_cannot_change_identity_fields(): void
    {
        $user = $this->actingAsRole('patient');
        $patient = Patient::factory()->forUser($user)->create(['first_name' => 'Real', 'date_of_birth' => '1990-01-01']);

        $this->patchJson('/api/v1/me/patient', ['first_name' => 'Fake', 'date_of_birth' => '2000-01-01'])->assertOk();

        $this->assertSame('Real', $patient->fresh()->first_name);
        $this->assertSame('1990-01-01', $patient->fresh()->date_of_birth->toDateString());
    }

    public function test_staff_without_update_own_permission_gets_403(): void
    {
        $user = $this->actingAsRole('receptionist');
        Patient::factory()->forUser($user)->create();

        $this->patchJson('/api/v1/me/patient', ['address' => 'x'])->assertForbidden();
    }
}
