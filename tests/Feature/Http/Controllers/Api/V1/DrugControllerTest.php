<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\StockMovementReason;
use App\Models\AuditLog;
use App\Models\Drug;
use App\Services\Pharmacy\StockLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DrugControllerTest extends TestCase
{
    use RefreshDatabase;

    private function amoxicillin(int $stock = 100): Drug
    {
        return Drug::factory()->create(['code' => 'AMOX500', 'name' => 'Amoxicillin', 'strength' => '500mg', 'form' => 'capsule', 'unit' => 'capsule', 'unit_price' => 15, 'stock_quantity' => $stock, 'reorder_level' => 30]);
    }

    public function test_pharmacist_adds_a_drug_with_opening_stock(): void
    {
        $this->actingAsRole('pharmacist');

        $this->postJson('/api/v1/drugs', ['code' => 'para500', 'name' => 'Paracetamol', 'form' => 'tablet', 'strength' => '500mg', 'unit' => 'tablet', 'unit_price' => 2, 'stock_quantity' => 1000, 'reorder_level' => 200])
            ->assertCreated()
            ->assertJsonPath('message', 'Paracetamol 500mg tablet added to the catalogue.')
            ->assertJsonPath('data.code', 'PARA500')
            ->assertJsonPath('data.stock_quantity', 1000);

        $movement = Drug::query()->sole()->movements()->sole();
        $this->assertSame([1000, 1000, 'restock', 'Opening stock'], [$movement->change, $movement->balance_after, $movement->reason->value, $movement->note]);
    }

    public function test_doctor_sees_catalogue_with_availability(): void
    {
        $this->amoxicillin(10);
        Drug::factory()->create(['is_active' => false]);
        $this->actingAsRole('doctor');

        $this->getJson('/api/v1/drugs?q=amox')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.display_name', 'Amoxicillin 500mg capsule')
            ->assertJsonPath('data.0.low_stock', true)
            ->assertJsonPath('data.0.in_stock', true);
    }

    public function test_low_stock_filter(): void
    {
        $this->amoxicillin(10);
        Drug::factory()->create(['stock_quantity' => 500, 'reorder_level' => 20]);
        $this->actingAsRole('pharmacist');

        $this->getJson('/api/v1/drugs?low_stock=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'AMOX500');
    }

    public function test_restock_adds_and_records_a_movement(): void
    {
        $drug = $this->amoxicillin(10);
        $pharmacist = $this->actingAsRole('pharmacist');

        $this->postJson('/api/v1/drugs/AMOX500/stock', ['change' => 200, 'reason' => 'restock', 'reference' => 'DN-4471'])
            ->assertOk()
            ->assertJsonPath('message', 'Stock updated: 210 capsules on hand.')
            ->assertJsonPath('data.low_stock', false);

        $this->getJson('/api/v1/drugs/AMOX500/movements')
            ->assertOk()
            ->assertJsonPath('data.0.change', 200)
            ->assertJsonPath('data.0.balance_after', 210)
            ->assertJsonPath('data.0.reference', 'DN-4471')
            ->assertJsonPath('data.0.by', $pharmacist->name);
        $this->assertEquals(['stock_quantity' => 210, 'reason' => 'restock'], AuditLog::query()->where('event', 'stock_adjusted')->sole()->new_values);
        $this->assertSame(210, $drug->fresh()->stock_quantity);
    }

    public function test_adjustment_needs_a_reason_note(): void
    {
        $this->amoxicillin();
        $this->actingAsRole('pharmacist');

        $this->postJson('/api/v1/drugs/AMOX500/stock', ['change' => -5, 'reason' => 'adjustment'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.note.0', 'Explain the adjustment (e.g. "expired", "count correction").');

        $this->postJson('/api/v1/drugs/AMOX500/stock', ['change' => -5, 'reason' => 'adjustment', 'note' => 'expired'])
            ->assertOk()->assertJsonPath('data.stock_quantity', 95);
    }

    public function test_restock_cannot_remove_stock(): void
    {
        $this->amoxicillin();
        $this->actingAsRole('pharmacist');

        $this->postJson('/api/v1/drugs/AMOX500/stock', ['change' => -5, 'reason' => 'restock'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Restocks and returns add stock. Use an adjustment to remove stock.');
    }

    public function test_stock_never_goes_negative(): void
    {
        $this->amoxicillin(3);
        $this->actingAsRole('pharmacist');

        $this->postJson('/api/v1/drugs/AMOX500/stock', ['change' => -5, 'reason' => 'adjustment', 'note' => 'count'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Only 3 capsules of Amoxicillin 500mg capsule in stock.');
        $this->assertSame(3, Drug::query()->sole()->stock_quantity);
    }

    public function test_dispense_movements_are_not_audited_separately(): void
    {
        $drug = $this->amoxicillin();

        app(StockLedger::class)->move($drug, -10, StockMovementReason::Dispense, null, 'RX-000001');

        $this->assertSame(90, $drug->stock_quantity);
        $this->assertSame(0, AuditLog::query()->where('event', 'stock_adjusted')->count());
    }

    public function test_price_change_is_audited(): void
    {
        $this->amoxicillin();
        $this->actingAsRole('pharmacist');

        $this->patchJson('/api/v1/drugs/AMOX500', ['unit_price' => 18])->assertOk()->assertJsonPath('data.unit_price', 18);

        $this->assertNotNull(AuditLog::query()->where('auditable_type', 'drug')->where('event', 'updated')->first());
    }

    public function test_doctor_cannot_change_stock_or_catalogue(): void
    {
        $this->amoxicillin();
        $this->actingAsRole('doctor');

        $this->postJson('/api/v1/drugs/AMOX500/stock', ['change' => 5, 'reason' => 'restock'])->assertForbidden();
        $this->patchJson('/api/v1/drugs/AMOX500', ['unit_price' => 1])->assertForbidden();
    }

    public function test_receptionist_cannot_view_catalogue(): void
    {
        $this->actingAsRole('receptionist');

        $this->getJson('/api/v1/drugs')->assertForbidden();
    }
}
