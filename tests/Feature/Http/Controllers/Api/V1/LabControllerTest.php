<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Models\AuditLog;
use App\Models\LabOrder;
use App\Models\LabTestParameter;
use App\Models\Patient;
use App\Models\Visit;
use Database\Seeders\LabCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LabControllerTest extends TestCase
{
    use RefreshDatabase;

    private Visit $visit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(LabCatalogSeeder::class);
        $this->visit = Visit::factory()->for(Patient::factory()->create(['date_of_birth' => '1990-01-01']))->create();
    }

    private function order(array $tests = ['FBC', 'MAL-RDT'], string $priority = 'urgent'): string
    {
        $this->actingAsRole('doctor');

        return $this->postJson("/api/v1/visits/{$this->visit->ulid}/lab-orders", ['tests' => $tests, 'priority' => $priority, 'clinical_notes' => 'Fever 3 days'])
            ->assertCreated()->json('data.id');
    }

    private function collected(array $tests = ['FBC', 'MAL-RDT']): LabOrder
    {
        $id = $this->order($tests);
        $this->actingAsRole('lab_technician');
        $this->postJson("/api/v1/lab-orders/{$id}/collect")->assertOk();

        return LabOrder::query()->where('ulid', $id)->sole();
    }

    public function test_catalogue_lists_tests_with_parameters_and_ranges(): void
    {
        $this->actingAsRole('doctor');

        $fbc = collect($this->getJson('/api/v1/lab-tests')->assertOk()->json('data'))->firstWhere('code', 'FBC');

        $this->assertSame('Full blood count', $fbc['name']);
        $this->assertSame(['code' => 'HB', 'name' => 'Haemoglobin', 'value_type' => 'numeric', 'unit' => 'g/dL', 'reference_range' => '12–17.5', 'choices' => null], $fbc['parameters'][0]);
    }

    public function test_doctor_sends_patient_to_the_lab(): void
    {
        $doctor = $this->actingAsRole('doctor');

        $response = $this->postJson("/api/v1/visits/{$this->visit->ulid}/lab-orders", ['tests' => ['FBC', 'MAL-RDT'], 'priority' => 'urgent', 'clinical_notes' => 'Fever 3 days'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'ordered')
            ->assertJsonPath('data.priority', 'urgent')
            ->assertJsonPath('data.ordered_by', $doctor->name)
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.status', 'pending');

        $this->assertMatchesRegularExpression('/^LAB-\d{6}$/', $response->json('data.order_no'));
        $this->assertSame("Lab order {$response->json('data.order_no')} sent to the lab.", $response->json('message'));
        $this->assertSame(['FBC', 'MAL-RDT'], AuditLog::query()->where('event', 'lab_ordered')->sole()->new_values['tests']);
    }

    public function test_unknown_test_returns_422(): void
    {
        $this->actingAsRole('doctor');

        $this->postJson("/api/v1/visits/{$this->visit->ulid}/lab-orders", ['tests' => ['FBC', 'XRAY']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.tests.0', 'One or more tests are unknown or inactive: XRAY.');
    }

    public function test_cannot_order_for_checked_out_visit(): void
    {
        $this->actingAsRole('doctor');
        $visit = Visit::factory()->checkedOut()->create();

        $this->postJson("/api/v1/visits/{$visit->ulid}/lab-orders", ['tests' => ['FBC']])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Lab tests can only be ordered for a patient with an active visit.');
    }

    public function test_lab_worklist_shows_stat_first(): void
    {
        $routine = $this->order(['RBS'], 'routine');
        $stat = $this->order(['FBC'], 'stat');
        $this->actingAsRole('lab_technician');

        $this->getJson('/api/v1/lab-orders')
            ->assertOk()
            ->assertJsonPath('data.0.id', $stat)
            ->assertJsonPath('data.1.id', $routine)
            ->assertJsonPath('data.0.allowed_actions', ['collect', 'cancel']);
    }

    public function test_collecting_labels_each_specimen(): void
    {
        $id = $this->order();
        $tech = $this->actingAsRole('lab_technician');

        $response = $this->postJson("/api/v1/lab-orders/{$id}/collect")
            ->assertOk()
            ->assertJsonPath('data.status', 'sample_collected')
            ->assertJsonPath('data.collected_by', $tech->name)
            ->assertJsonPath('data.allowed_actions', ['record_results', 'cancel']);

        $orderNo = $response->json('data.order_no');
        $this->assertSame(["{$orderNo}-1", "{$orderNo}-2"], collect($response->json('data.items'))->pluck('specimen_label')->all());
    }

    public function test_results_before_collection_return_422(): void
    {
        $this->order(['RBS']);
        $this->actingAsRole('lab_technician');
        $item = LabOrder::query()->sole()->items()->sole();

        $this->postJson("/api/v1/lab-order-items/{$item->ulid}/results", ['results' => ['GLU' => '5.4']])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Collect the sample before entering results.');
    }

    public function test_recording_results_flags_values_and_completes_the_order(): void
    {
        $order = $this->collected(['FBC', 'MAL-RDT']);
        [$fbc, $malaria] = $order->items()->get()->all();

        $this->postJson("/api/v1/lab-order-items/{$fbc->ulid}/results", ['results' => ['HB' => '10.9', 'WBC' => '7.2', 'PLT' => '250']])
            ->assertOk()
            ->assertJsonPath('message', 'Results recorded. Some values are outside the reference range.')
            ->assertJsonPath('data.status', 'in_progress')
            ->assertJsonPath('data.items.0.results.0.flag', 'low')
            ->assertJsonPath('data.items.0.results.0.reference_range', '12–17.5')
            ->assertJsonPath('data.items.0.results.1.flag', 'normal');

        $this->postJson("/api/v1/lab-order-items/{$malaria->ulid}/results", ['results' => ['RESULT' => 'Positive (P. falciparum)'], 'notes' => 'Faint line'])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.items.1.results.0.flag', 'abnormal')
            ->assertJsonPath('data.has_abnormal', true)
            ->assertJsonPath('data.has_critical', false);
    }

    public function test_critical_value_is_called_out(): void
    {
        $item = $this->collected(['RBS'])->items()->sole();

        $this->postJson("/api/v1/lab-order-items/{$item->ulid}/results", ['results' => ['GLU' => '2.1']])
            ->assertOk()
            ->assertJsonPath('message', 'Results recorded. CRITICAL values: inform the doctor immediately.')
            ->assertJsonPath('data.items.0.results.0.flag', 'critical_low')
            ->assertJsonPath('data.has_critical', true);
    }

    public function test_result_validation_messages(): void
    {
        $item = $this->collected(['FBC'])->items()->sole();

        $this->postJson("/api/v1/lab-order-items/{$item->ulid}/results", ['results' => ['HB' => 'high', 'WBC' => '5', 'XYZ' => '1']])
            ->assertUnprocessable()
            ->assertJsonPath('errors', [
                'results.HB' => ['Haemoglobin must be a number in g/dL.'],
                'results.PLT' => ['Enter a result for Platelets.'],
                'results.XYZ' => ['This test has no such parameter.'],
            ]);
    }

    public function test_choice_result_must_be_a_listed_option(): void
    {
        $item = $this->collected(['MAL-RDT'])->items()->sole();

        $this->postJson("/api/v1/lab-order-items/{$item->ulid}/results", ['results' => ['RESULT' => 'Maybe']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['results.RESULT']);
    }

    public function test_results_cannot_be_entered_twice(): void
    {
        $item = $this->collected(['RBS'])->items()->sole();
        $this->postJson("/api/v1/lab-order-items/{$item->ulid}/results", ['results' => ['GLU' => '5.0']])->assertOk();

        $this->postJson("/api/v1/lab-order-items/{$item->ulid}/results", ['results' => ['GLU' => '5.0']])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This lab order is completed.');
    }

    public function test_doctor_cancels_before_results(): void
    {
        $id = $this->order();

        $this->postJson("/api/v1/lab-orders/{$id}/cancel", ['reason' => 'Ordered in error'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.items.0.status', 'cancelled');
    }

    public function test_cannot_cancel_after_results(): void
    {
        $order = $this->collected(['FBC', 'RBS']);
        $this->postJson('/api/v1/lab-order-items/'.$order->items()->first()->ulid.'/results', ['results' => ['HB' => '13', 'WBC' => '6', 'PLT' => '200']])->assertOk();

        $this->postJson("/api/v1/lab-orders/{$order->ulid}/cancel", ['reason' => 'x'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Some results are already recorded. This order can no longer be cancelled.');
    }

    public function test_doctor_sees_results_for_the_visit_and_patient(): void
    {
        $item = $this->collected(['RBS'])->items()->sole();
        $this->postJson("/api/v1/lab-order-items/{$item->ulid}/results", ['results' => ['GLU' => '5.0']])->assertOk();
        $this->actingAsRole('doctor');

        $this->getJson("/api/v1/visits/{$this->visit->ulid}/lab-orders")->assertOk()->assertJsonPath('data.0.items.0.results.0.value', '5.0');
        $this->getJson("/api/v1/patients/{$this->visit->patient->ulid}/lab-orders")->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_patient_sees_own_completed_results(): void
    {
        $item = $this->collected(['RBS'])->items()->sole();
        $this->postJson("/api/v1/lab-order-items/{$item->ulid}/results", ['results' => ['GLU' => '5.0']])->assertOk();
        $user = $this->actingAsRole('patient');
        $this->visit->patient->update(['user_id' => $user->id]);

        $this->getJson('/api/v1/me/lab-results')->assertOk()->assertJsonCount(1, 'data');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function forbidden(): array
    {
        return [
            'nurse orders' => ['nurse', 'order'],
            'lab tech orders' => ['lab_technician', 'order'],
            'doctor records results' => ['doctor', 'results'],
            'receptionist collects' => ['receptionist', 'collect'],
            'patient lists worklist' => ['patient', 'list'],
        ];
    }

    #[DataProvider('forbidden')]
    public function test_roles_without_lab_permissions_get_403(string $role, string $action): void
    {
        $order = $this->collected(['RBS']);
        $this->actingAsRole($role);

        match ($action) {
            'order' => $this->postJson("/api/v1/visits/{$this->visit->ulid}/lab-orders", ['tests' => ['FBC']])->assertForbidden(),
            'results' => $this->postJson('/api/v1/lab-order-items/'.$order->items()->sole()->ulid.'/results', ['results' => ['GLU' => '5']])->assertForbidden(),
            'collect' => $this->postJson("/api/v1/lab-orders/{$order->ulid}/collect")->assertForbidden(),
            'list' => $this->getJson('/api/v1/lab-orders')->assertForbidden(),
        };
    }

    public function test_numeric_flag_boundaries(): void
    {
        $glucose = LabTestParameter::query()->where('code', 'GLU')->sole();

        $this->assertSame('critical_low', $glucose->flag('2.5')->value);
        $this->assertSame('low', $glucose->flag('3.8')->value);
        $this->assertSame('normal', $glucose->flag('3.9')->value);
        $this->assertSame('normal', $glucose->flag('7.8')->value);
        $this->assertSame('high', $glucose->flag('7.9')->value);
        $this->assertSame('critical_high', $glucose->flag('25')->value);
    }
}
