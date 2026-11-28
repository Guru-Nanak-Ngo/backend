<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Models\AppointmentFee;
use App\Models\Department;
use App\Models\Practitioner;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppointmentFeeControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_creates_department_price_rule(): void
    {
        $this->actingAsRole('hospital_admin');
        Department::factory()->create(['slug' => 'dental']);

        $this->postJson('/api/v1/appointment-fees', ['label' => 'Dental consultation', 'department' => 'dental', 'amount' => 1500])
            ->assertCreated()
            ->assertJsonPath('data.department.slug', 'dental')
            ->assertJsonPath('data.amount', 1500)
            ->assertJsonPath('data.specificity', 2);
    }

    public function test_duplicate_active_combination_returns_422(): void
    {
        $this->actingAsRole('hospital_admin');
        $department = Department::factory()->create(['slug' => 'dental']);
        AppointmentFee::factory()->create(['department_id' => $department->id]);

        $this->postJson('/api/v1/appointment-fees', ['label' => 'Again', 'department' => 'dental', 'amount' => 900])
            ->assertUnprocessable()
            ->assertJsonPath('errors.amount.0', 'An active price already exists for this combination. Edit that rule instead.');
    }

    public function test_practitioner_outside_department_returns_422(): void
    {
        $this->actingAsRole('hospital_admin');
        Department::factory()->create(['slug' => 'dental']);
        $practitioner = Practitioner::factory()->create();

        $this->postJson('/api/v1/appointment-fees', ['label' => 'x', 'department' => 'dental', 'practitioner' => $practitioner->ulid, 'amount' => 900])
            ->assertUnprocessable()
            ->assertJsonPath('errors.practitioner.0', 'The practitioner does not work in this department.');
    }

    public function test_negative_amount_returns_422(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->postJson('/api/v1/appointment-fees', ['label' => 'x', 'amount' => -1])->assertUnprocessable()->assertJsonValidationErrors(['amount']);
    }

    public function test_update_keeps_rule_unique_check_off_itself(): void
    {
        $this->actingAsRole('hospital_admin');
        $fee = AppointmentFee::factory()->create(['amount' => 1000]);

        $this->putJson("/api/v1/appointment-fees/{$fee->ulid}", ['label' => 'General', 'amount' => 1100])
            ->assertOk()
            ->assertJsonPath('message', 'Price rule updated. Existing appointments keep their original price.')
            ->assertJsonPath('data.amount', 1100);
    }

    public function test_accountant_can_view_but_not_change_prices(): void
    {
        $this->actingAsRole('accountant');
        $fee = AppointmentFee::factory()->create();

        $this->getJson('/api/v1/appointment-fees')->assertOk()->assertJsonCount(1, 'data');
        $this->deleteJson("/api/v1/appointment-fees/{$fee->ulid}")->assertForbidden();
    }

    public function test_doctor_cannot_list_price_rules_403(): void
    {
        $this->actingAsRole('doctor');

        $this->getJson('/api/v1/appointment-fees')->assertForbidden();
    }

    public function test_staff_quote_returns_resolved_price(): void
    {
        $this->actingAsRole('receptionist');
        app(Settings::class)->set('billing', ['appointment_fees_enabled' => true]);
        $department = Department::factory()->create(['slug' => 'dental']);
        AppointmentFee::factory()->create(['label' => 'Dental', 'department_id' => $department->id, 'amount' => 1500]);

        $this->getJson('/api/v1/appointment-fees/quote?department=dental')
            ->assertOk()
            ->assertExactJson(['success' => true, 'message' => 'OK', 'meta' => [], 'errors' => null, 'data' => [
                'required' => true, 'amount' => 1500, 'currency' => 'KES', 'label' => 'Dental',
            ]]);
    }

    public function test_public_quote_is_free_while_fees_are_disabled(): void
    {
        Department::factory()->create(['slug' => 'dental']);

        $this->getJson('/api/v1/public/fees/quote?department=dental&visit_type=follow_up')
            ->assertOk()
            ->assertJsonPath('data.required', false)
            ->assertJsonPath('data.amount', 0);
    }
}
