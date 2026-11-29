<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Models\AuditLog;
use App\Services\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SettingsControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_returns_401_without_token(): void
    {
        $this->getJson('/api/v1/settings')->assertUnauthorized();
    }

    public function test_index_only_lists_groups_the_user_can_view(): void
    {
        $this->actingAsRole('accountant');

        $response = $this->getJson('/api/v1/settings')->assertOk();

        $this->assertSame(['billing'], array_keys($response->json('data')));
        $this->assertFalse($response->json('data.billing.can_update'));
    }

    public function test_hospital_admin_sees_every_group(): void
    {
        $this->actingAsRole('hospital_admin');

        $response = $this->getJson('/api/v1/settings')->assertOk();

        $this->assertSame(['hospital', 'appointments', 'registration', 'triage', 'visits', 'pharmacy', 'lab', 'ai', 'billing', 'mpesa'], array_keys($response->json('data')));
    }

    public function test_show_returns_values_and_form_schema(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->getJson('/api/v1/settings/billing')
            ->assertOk()
            ->assertJsonPath('data.values.appointment_fees_enabled', false)
            ->assertJsonPath('data.values.payment_timing', 'at_booking')
            ->assertJsonPath('data.schema.payment_timing.type', 'enum')
            ->assertJsonPath('data.schema.payment_timing.options.at_reception', 'At reception on arrival')
            ->assertJsonPath('data.can_update', true);
    }

    public function test_show_unknown_group_returns_404(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->getJson('/api/v1/settings/nope')->assertNotFound();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function forbiddenReads(): array
    {
        return [
            'doctor reading mpesa' => ['doctor', 'mpesa'],
            'receptionist reading mpesa' => ['receptionist', 'mpesa'],
            'accountant reading mpesa' => ['accountant', 'mpesa'],
            'patient reading hospital' => ['patient', 'hospital'],
        ];
    }

    #[DataProvider('forbiddenReads')]
    public function test_show_returns_403_without_group_view_permission(string $role, string $group): void
    {
        $this->actingAsRole($role);

        $this->getJson("/api/v1/settings/{$group}")->assertForbidden();
    }

    public function test_update_saves_partial_values(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->putJson('/api/v1/settings/billing', [
            'appointment_fees_enabled' => true,
            'payment_timing' => 'on_approval',
            'default_fee' => 1500,
        ])->assertOk()
            ->assertJsonPath('message', 'Settings saved.')
            ->assertJsonPath('data.values.appointment_fees_enabled', true)
            ->assertJsonPath('data.values.payment_timing', 'on_approval');

        $this->assertSame(1500.0, app(Settings::class)->get('billing.default_fee'));
        $this->assertSame(15, app(Settings::class)->get('billing.payment_window_minutes'));
    }

    public function test_update_with_no_changes_reports_no_changes_and_writes_no_audit(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->putJson('/api/v1/settings/appointments', ['max_days_ahead' => 30])
            ->assertOk()
            ->assertJsonPath('message', 'No changes.');

        $this->assertSame(0, AuditLog::query()->where('event', 'settings_changed')->count());
    }

    public function test_update_rejects_unknown_key_with_422(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->putJson('/api/v1/settings/billing', ['free_money' => true])
            ->assertUnprocessable()
            ->assertJsonPath('errors.free_money.0', 'This setting does not exist.');
    }

    public function test_update_rejects_readonly_callback_token_with_422(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->putJson('/api/v1/settings/mpesa', ['callback_token' => 'attacker-chosen'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.callback_token.0', 'This setting is read-only.');
    }

    public function test_update_rejects_invalid_enum_and_out_of_range_values_with_422(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->putJson('/api/v1/settings/billing', ['payment_timing' => 'never', 'payment_window_minutes' => 0])
            ->assertUnprocessable()
            ->assertJsonPath('errors.payment_timing.0', 'The selected payment timing is invalid.')
            ->assertJsonPath('errors.payment_window_minutes.0', 'The payment window minutes field must be at least 2.');
    }

    public function test_update_rejects_null_for_setting_with_a_default_with_422(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->putJson('/api/v1/settings/appointments', ['max_days_ahead' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['max_days_ahead']);
    }

    public function test_accountant_cannot_update_billing_403(): void
    {
        $this->actingAsRole('accountant');

        $this->putJson('/api/v1/settings/billing', ['appointment_fees_enabled' => true])->assertForbidden();

        $this->assertFalse(app(Settings::class)->get('billing.appointment_fees_enabled'));
    }

    public function test_mpesa_secrets_are_masked_in_response_and_redacted_in_audit(): void
    {
        $this->actingAsRole('hospital_admin');

        $this->putJson('/api/v1/settings/mpesa', [
            'consumer_key' => 'ck_live_1234567890',
            'shortcode' => '174379',
        ])->assertOk()
            ->assertJsonPath('data.values.consumer_key', ['has_value' => true, 'preview' => '••••7890'])
            ->assertJsonPath('data.values.shortcode', '174379')
            ->assertDontSee('ck_live_1234567890');

        $log = AuditLog::query()->where('event', 'settings_changed')->sole();
        $this->assertEquals(['group' => 'mpesa', 'consumer_key' => '[redacted]', 'shortcode' => '174379'], $log->new_values);
        $this->assertSame(['settings', 'payments'], $log->tags);
        $this->assertStringNotContainsString('ck_live_1234567890', json_encode($log->getAttributes()));
    }

    public function test_mpesa_connection_test_succeeds_with_valid_credentials(): void
    {
        $this->actingAsRole('hospital_admin');
        app(Settings::class)->set('mpesa', ['consumer_key' => 'key', 'consumer_secret' => 'secret']);
        Http::fake(['sandbox.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'abc', 'expires_in' => '3599'])]);

        $this->postJson('/api/v1/settings/mpesa/test')
            ->assertOk()
            ->assertJsonPath('data', ['environment' => 'sandbox', 'connected' => true]);

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Basic '.base64_encode('key:secret'))
            && str_contains($request->url(), 'grant_type=client_credentials'));
    }

    public function test_mpesa_connection_test_uses_production_url_when_live(): void
    {
        $this->actingAsRole('hospital_admin');
        app(Settings::class)->set('mpesa', ['consumer_key' => 'key', 'consumer_secret' => 'secret', 'environment' => 'production']);
        Http::fake(['api.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'abc'])]);

        $this->postJson('/api/v1/settings/mpesa/test')->assertOk();
    }

    public function test_mpesa_connection_test_returns_422_when_credentials_rejected(): void
    {
        $this->actingAsRole('hospital_admin');
        app(Settings::class)->set('mpesa', ['consumer_key' => 'key', 'consumer_secret' => 'wrong']);
        Http::fake(['*' => Http::response(['errorMessage' => 'Invalid credentials'], 400)]);

        $this->postJson('/api/v1/settings/mpesa/test')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Safaricom rejected the consumer key/secret for the selected environment.');
    }

    public function test_mpesa_connection_test_returns_422_when_not_configured(): void
    {
        $this->actingAsRole('hospital_admin');
        Http::fake();

        $this->postJson('/api/v1/settings/mpesa/test')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'M-Pesa consumer key and secret are not set.');

        Http::assertNothingSent();
    }

    public function test_rotate_callback_token_changes_callback_url(): void
    {
        $this->actingAsRole('hospital_admin');
        $before = app(Settings::class)->mpesaCallbackUrl();

        $after = $this->postJson('/api/v1/settings/mpesa/rotate-callback-token')->assertOk()->json('data.callback_url');

        $this->assertNotSame($before, $after);
        $this->assertSame($after, app(Settings::class)->mpesaCallbackUrl());
    }

    public function test_doctor_cannot_test_or_rotate_mpesa_403(): void
    {
        $this->actingAsRole('doctor');

        $this->postJson('/api/v1/settings/mpesa/test')->assertForbidden();
        $this->postJson('/api/v1/settings/mpesa/rotate-callback-token')->assertForbidden();
    }
}
