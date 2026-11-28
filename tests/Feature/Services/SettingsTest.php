<?php

namespace Tests\Feature\Services;

use App\Models\Setting;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    private function settings(): Settings
    {
        return app(Settings::class);
    }

    public function test_unset_values_fall_back_to_typed_defaults(): void
    {
        $this->assertFalse($this->settings()->get('billing.appointment_fees_enabled'));
        $this->assertSame(30, $this->settings()->get('appointments.max_days_ahead'));
        $this->assertSame(0.0, $this->settings()->get('billing.default_fee'));
        $this->assertSame('sandbox', $this->settings()->get('mpesa.environment'));
    }

    public function test_set_persists_and_casts_values(): void
    {
        $changed = $this->settings()->set('billing', ['appointment_fees_enabled' => '1', 'default_fee' => '1500.5']);

        $this->assertSame(['appointment_fees_enabled', 'default_fee'], $changed);
        $this->assertTrue($this->settings()->get('billing.appointment_fees_enabled'));
        $this->assertSame(1500.5, $this->settings()->get('billing.default_fee'));
    }

    public function test_setting_the_same_value_reports_no_change(): void
    {
        $this->settings()->set('appointments', ['max_days_ahead' => 45]);

        $this->assertSame([], $this->settings()->set('appointments', ['max_days_ahead' => 45]));
    }

    public function test_secrets_are_encrypted_at_rest_and_in_cache(): void
    {
        $this->settings()->set('mpesa', ['consumer_secret' => 'super-secret-value']);
        $this->settings()->get('mpesa.consumer_secret');

        $row = Setting::query()->where('key', 'consumer_secret')->sole();
        $this->assertTrue($row->is_encrypted);
        $this->assertStringNotContainsString('super-secret-value', $row->value);
        $this->assertStringNotContainsString('super-secret-value', serialize(Cache::get('settings.values')));
        $this->assertSame('super-secret-value', $this->settings()->get('mpesa.consumer_secret'));
    }

    public function test_present_masks_secrets_and_hides_callback_token(): void
    {
        config(['app.url' => 'https://nanak-api.techlup.co.ke']);
        $this->settings()->set('mpesa', ['passkey' => 'bfb279f9aa9bdbcf158e97dd71a467cd2e0c893059b10f78e6b72ada1ed2c919']);

        $presented = $this->settings()->present('mpesa');

        $this->assertSame(['has_value' => true, 'preview' => '••••c919'], $presented['passkey']);
        $this->assertSame(['has_value' => false, 'preview' => null], $presented['consumer_key']);
        $this->assertArrayNotHasKey('callback_token', $presented);
        $this->assertStringStartsWith('https://nanak-api.techlup.co.ke/api/v1/payments/mpesa/callback/', $presented['callback_url']);
    }

    public function test_callback_token_is_stable_until_rotated(): void
    {
        $first = $this->settings()->mpesaCallbackToken();

        $this->assertSame($first, $this->settings()->mpesaCallbackToken());
        $this->assertNotSame($first, $this->settings()->rotateMpesaCallbackToken());
        $this->assertSame(48, strlen($first));
    }

    public function test_null_clears_a_value_back_to_null(): void
    {
        $this->settings()->set('hospital', ['phone' => '+254700000000']);
        $this->settings()->set('hospital', ['phone' => null]);

        $this->assertNull($this->settings()->get('hospital.phone'));
    }
}
