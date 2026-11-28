<?php

namespace Tests;

use App\Models\User;
use App\Services\Ai\ClaudeClient;
use App\Services\RbacMatrix;
use App\Services\Settings;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

abstract class TestCase extends BaseTestCase
{
    /**
     * Sync config/rbac.php into the test database.
     */
    protected function seedRbac(): void
    {
        app(RbacMatrix::class)->sync();
    }

    /**
     * Create a user holding the given role (roles are synced first).
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function userWithRole(string $role, array $attributes = []): User
    {
        $this->seedRbac();

        return User::factory()->create($attributes)->assignRole($role);
    }

    /**
     * Authenticate a Sanctum request as a new user holding the given role.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function actingAsRole(string $role, array $attributes = []): User
    {
        $user = $this->userWithRole($role, $attributes);
        Sanctum::actingAs($user);

        return $user;
    }

    /**
     * Turn on appointment fees + M-Pesa (sandbox) and fake Daraja.
     *
     * @param  array<string, mixed>  $billing
     * @param  array<string, mixed>|null  $stkResponse
     */
    protected function enableMpesaPayments(array $billing = [], ?array $stkResponse = null): void
    {
        app(Settings::class)->set('billing', ['appointment_fees_enabled' => true, 'payment_timing' => 'at_booking', ...$billing]);
        app(Settings::class)->set('mpesa', [
            'enabled' => true,
            'environment' => 'sandbox',
            'consumer_key' => 'test-key',
            'consumer_secret' => 'test-secret',
            'passkey' => 'test-passkey',
            'shortcode' => '174379',
        ]);

        Http::fake([
            'sandbox.safaricom.co.ke/oauth/*' => Http::response(['access_token' => 'token-123', 'expires_in' => '3599']),
            'sandbox.safaricom.co.ke/mpesa/stkpush/*' => fn () => Http::response($stkResponse ?? [
                'MerchantRequestID' => 'mr-1',
                'CheckoutRequestID' => 'ws_CO_'.bin2hex(random_bytes(8)),
                'ResponseCode' => '0',
                'ResponseDescription' => 'Success. Request accepted for processing',
                'CustomerMessage' => 'Success. Request accepted for processing',
            ]),
        ]);
    }

    /**
     * A Daraja STK callback body.
     *
     * @return array<string, mixed>
     */
    protected function mpesaCallback(string $checkoutRequestId, int $resultCode = 0, string $receipt = 'TKR1ABC2DE', float $amount = 1000): array
    {
        $callback = [
            'MerchantRequestID' => 'mr-1',
            'CheckoutRequestID' => $checkoutRequestId,
            'ResultCode' => $resultCode,
            'ResultDesc' => match ($resultCode) {
                0 => 'The service request is processed successfully.',
                1032 => 'Request cancelled by user',
                1037 => 'DS timeout user cannot be reached',
                default => 'The balance is insufficient for the transaction.',
            },
        ];

        if ($resultCode === 0) {
            $callback['CallbackMetadata'] = ['Item' => [
                ['Name' => 'Amount', 'Value' => $amount],
                ['Name' => 'MpesaReceiptNumber', 'Value' => $receipt],
                ['Name' => 'TransactionDate', 'Value' => 20261129120500],
                ['Name' => 'PhoneNumber', 'Value' => 254712345678],
            ]];
        }

        return ['Body' => ['stkCallback' => $callback]];
    }

    /**
     * Configure AI settings and route Claude calls to canned responses.
     * Returns a reference to the captured requests ([['request' => PSR-7 request], ...]).
     *
     * @param  list<array<string, mixed>|Response>  $responses  Messages API bodies (arrays) or raw responses
     * @return \ArrayObject<int, array<string, mixed>>
     */
    protected function fakeClaude(array $responses): \ArrayObject
    {
        app(Settings::class)->set('ai', ['notes_enabled' => true, 'anthropic_api_key' => 'sk-ant-test', 'azure_speech_key' => 'azure-test']);

        $history = new \ArrayObject;
        $stack = HandlerStack::create(new MockHandler(array_map(
            fn ($body) => $body instanceof Response ? $body : new Response(200, ['Content-Type' => 'application/json'], json_encode($body)),
            $responses,
        )));
        $stack->push(Middleware::history($history));

        $this->app->instance(ClaudeClient::class, new ClaudeClient(app(Settings::class), new GuzzleClient(['handler' => $stack])));

        return $history;
    }

    /**
     * A Messages API response whose text block is the given JSON.
     *
     * @param  array<string, mixed>  $json
     * @return array<string, mixed>
     */
    protected function claudeMessage(array $json, string $stopReason = 'end_turn'): array
    {
        return [
            'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
            'content' => [['type' => 'text', 'text' => json_encode($json)]],
            'stop_reason' => $stopReason, 'stop_sequence' => null, 'stop_details' => null,
            'usage' => ['input_tokens' => 1200, 'output_tokens' => 800],
        ];
    }
}
