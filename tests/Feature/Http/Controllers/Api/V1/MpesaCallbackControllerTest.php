<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Enums\PaymentStatus;
use App\Enums\TransactionStatus;
use App\Models\Appointment;
use App\Models\Payment;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MpesaCallbackControllerTest extends TestCase
{
    use RefreshDatabase;

    private function callbackUrl(): string
    {
        return '/api/v1/payments/mpesa/callback/'.app(Settings::class)->mpesaCallbackToken();
    }

    public function test_valid_callback_settles_payment_and_acknowledges_safaricom(): void
    {
        $appointment = Appointment::factory()->create(['fee_amount' => 1000, 'payment_status' => PaymentStatus::Pending]);
        $payment = Payment::factory()->for($appointment)->create(['checkout_request_id' => 'ws_CO_100']);

        $this->postJson($this->callbackUrl(), $this->mpesaCallback('ws_CO_100', receipt: 'TKR9XYZ123'))
            ->assertOk()
            ->assertExactJson(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);

        $this->assertSame(TransactionStatus::Success, $payment->fresh()->status);
        $this->assertSame('TKR9XYZ123', $payment->fresh()->mpesa_receipt);
        $this->assertSame(PaymentStatus::Paid, $appointment->fresh()->payment_status);
    }

    public function test_wrong_token_returns_404_and_changes_nothing(): void
    {
        $payment = Payment::factory()->create(['checkout_request_id' => 'ws_CO_100']);

        $this->postJson('/api/v1/payments/mpesa/callback/guessed-token', $this->mpesaCallback('ws_CO_100'))->assertNotFound();

        $this->assertSame(TransactionStatus::Pending, $payment->fresh()->status);
    }

    public function test_rotated_token_invalidates_old_url(): void
    {
        $old = $this->callbackUrl();
        app(Settings::class)->rotateMpesaCallbackToken();

        $this->postJson($old, $this->mpesaCallback('ws_CO_1'))->assertNotFound();
        $this->postJson($this->callbackUrl(), $this->mpesaCallback('ws_CO_1'))->assertOk();
    }

    public function test_unknown_request_is_still_acknowledged(): void
    {
        $this->postJson($this->callbackUrl(), $this->mpesaCallback('ws_CO_nobody'))
            ->assertOk()
            ->assertJsonPath('ResultCode', 0);
    }
}
