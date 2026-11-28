<?php

namespace Tests\Feature\Services;

use App\Enums\VisitType;
use App\Models\AppointmentFee;
use App\Models\Department;
use App\Models\Practitioner;
use App\Services\FeeResolver;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FeeResolverTest extends TestCase
{
    use RefreshDatabase;

    private Department $department;

    private Practitioner $practitioner;

    protected function setUp(): void
    {
        parent::setUp();

        app(Settings::class)->set('billing', ['appointment_fees_enabled' => true, 'default_fee' => 500]);
        $this->department = Department::factory()->create();
        $this->practitioner = Practitioner::factory()->for($this->department)->create();

        AppointmentFee::factory()->create(['label' => 'Any follow-up', 'visit_type' => VisitType::FollowUp, 'amount' => 600]);
        AppointmentFee::factory()->create(['label' => 'Department', 'department_id' => $this->department->id, 'amount' => 1000]);
        AppointmentFee::factory()->create(['label' => 'Department follow-up', 'department_id' => $this->department->id, 'visit_type' => VisitType::FollowUp, 'amount' => 800]);
        AppointmentFee::factory()->create(['label' => 'Specialist', 'practitioner_id' => $this->practitioner->id, 'amount' => 2500]);
        AppointmentFee::factory()->create(['label' => 'Specialist review', 'practitioner_id' => $this->practitioner->id, 'visit_type' => VisitType::Review, 'amount' => 1500]);
    }

    private function quote(?Practitioner $practitioner, VisitType $type, ?Department $department = null): array
    {
        return app(FeeResolver::class)->quote($department ?? $this->department, $practitioner, $type);
    }

    public function test_practitioner_and_visit_type_rule_wins(): void
    {
        $this->assertSame(1500.0, $this->quote($this->practitioner, VisitType::Review)['amount']);
    }

    public function test_practitioner_rule_beats_department_rules(): void
    {
        $this->assertSame(2500.0, $this->quote($this->practitioner, VisitType::FollowUp)['amount']);
    }

    public function test_any_doctor_is_priced_at_department_level(): void
    {
        $this->assertSame(800.0, $this->quote(null, VisitType::FollowUp)['amount']);
        $this->assertSame(1000.0, $this->quote(null, VisitType::New)['amount']);
    }

    public function test_visit_type_rule_applies_to_departments_without_their_own_price(): void
    {
        $other = Department::factory()->create();

        $this->assertSame(['required' => true, 'amount' => 600.0, 'currency' => 'KES', 'label' => 'Any follow-up'], array_diff_key($this->quote(null, VisitType::FollowUp, $other), ['rule_id' => 1]));
    }

    public function test_default_fee_applies_when_no_rule_matches(): void
    {
        $quote = $this->quote(null, VisitType::New, Department::factory()->create());

        $this->assertSame(500.0, $quote['amount']);
        $this->assertNull($quote['rule_id']);
        $this->assertSame('Consultation fee', $quote['label']);
    }

    public function test_inactive_rules_are_ignored(): void
    {
        AppointmentFee::query()->where('label', 'Specialist review')->update(['is_active' => false]);

        $this->assertSame(2500.0, $this->quote($this->practitioner, VisitType::Review)['amount']);
    }

    public function test_everything_is_free_while_fees_are_disabled(): void
    {
        app(Settings::class)->set('billing', ['appointment_fees_enabled' => false]);

        $this->assertSame(['required' => false, 'amount' => 0.0, 'currency' => 'KES', 'label' => 'Free', 'rule_id' => null], $this->quote($this->practitioner, VisitType::Review));
    }

    public function test_zero_price_rule_means_no_payment_required(): void
    {
        AppointmentFee::factory()->create(['department_id' => $this->department->id, 'visit_type' => VisitType::Review, 'amount' => 0]);

        $this->assertFalse($this->quote(null, VisitType::Review)['required']);
    }
}
