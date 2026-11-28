<?php

namespace Tests\Feature\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ApiConventionsTest extends TestCase
{
    public function test_status_endpoint_returns_success_envelope(): void
    {
        $response = $this->getJson('/api/v1/status');

        $response->assertOk()
            ->assertJsonStructure(['success', 'message', 'data' => ['name', 'version', 'time'], 'meta', 'errors'])
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.version', 'v1')
            ->assertJsonPath('errors', null);
    }

    public function test_generates_request_id_header_when_client_sends_none(): void
    {
        $response = $this->getJson('/api/v1/status');

        $this->assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{26}$/', (string) $response->headers->get('X-Request-Id'));
    }

    public function test_echoes_valid_client_request_id(): void
    {
        $this->getJson('/api/v1/status', ['X-Request-Id' => 'mobile-trace-12345'])
            ->assertHeader('X-Request-Id', 'mobile-trace-12345');
    }

    public function test_replaces_malformed_client_request_id(): void
    {
        $response = $this->getJson('/api/v1/status', ['X-Request-Id' => '<script>bad</script>']);

        $this->assertNotSame('<script>bad</script>', $response->headers->get('X-Request-Id'));
    }

    public function test_unknown_route_returns_404_error_envelope(): void
    {
        $this->getJson('/api/v1/does-not-exist')
            ->assertNotFound()
            ->assertExactJson([
                'success' => false,
                'message' => 'Resource not found.',
                'data' => null,
                'meta' => [],
                'errors' => null,
            ]);
    }

    public function test_wrong_method_returns_405_error_envelope(): void
    {
        $this->deleteJson('/api/v1/status')
            ->assertStatus(405)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Method not allowed.');
    }

    public function test_unexpected_exception_returns_500_without_leaking_message_outside_debug(): void
    {
        config(['app.debug' => false]);
        Route::get('/api/v1/_boom', fn () => throw new \RuntimeException('secret internal detail'));

        $this->getJson('/api/v1/_boom')
            ->assertStatus(500)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Server error.')
            ->assertDontSee('secret internal detail');
    }

    public function test_cors_preflight_allows_configured_frontend_origin(): void
    {
        config(['cors.allowed_origins' => ['http://localhost:5173']]);

        $this->options('/api/v1/status', [], [
            'Origin' => 'http://localhost:5173',
            'Access-Control-Request-Method' => 'GET',
        ])->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173');
    }

    public function test_protected_route_returns_401_json_even_without_accept_header(): void
    {
        $this->get('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Unauthenticated.');
    }

    public function test_validation_failure_returns_422_json_even_without_accept_header(): void
    {
        $this->post('/api/v1/auth/login', [])
            ->assertUnprocessable()
            ->assertJsonPath('errors.email.0', 'The email field is required.');
    }

    public function test_client_ip_and_https_are_read_from_reverse_proxy_headers(): void
    {
        Route::get('/api/v1/_whoami', fn (Request $request) => [
            'ip' => $request->ip(),
            'secure' => $request->secure(),
        ]);

        $this->getJson('/api/v1/_whoami', ['X-Forwarded-For' => '41.90.1.10', 'X-Forwarded-Proto' => 'https'])
            ->assertOk()
            ->assertExactJson(['ip' => '41.90.1.10', 'secure' => true]);
    }
}
