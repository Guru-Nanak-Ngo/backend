<?php

namespace Tests\Feature\Services\Ai;

use App\Services\Ai\ClaudeClient;
use App\Services\Settings;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ClaudeClientTest extends TestCase
{
    use RefreshDatabase;

    private const SCHEMA = ['type' => 'object', 'properties' => ['summary' => ['type' => 'string']], 'required' => ['summary'], 'additionalProperties' => false];

    private function assertAiError(callable $callback, int $status, string $message): void
    {
        try {
            $callback();
            $this->fail('Expected an AI error.');
        } catch (HttpException $exception) {
            $this->assertSame($status, $exception->getStatusCode());
            $this->assertSame($message, $exception->getMessage());
        }
    }

    public function test_structured_call_sends_schema_fallbacks_and_returns_parsed_json(): void
    {
        $history = $this->fakeClaude([$this->claudeMessage(['summary' => 'Viral URTI'])]);

        $result = app(ClaudeClient::class)->structured('You write notes.', 'Transcript...', self::SCHEMA);

        $this->assertSame(['summary' => 'Viral URTI'], $result['data']);
        $this->assertSame('claude-opus-5-5', $result['model']);

        $request = $history[0]['request'];
        $body = json_decode((string) $request->getBody(), true);
        $this->assertSame('Bearer sk-ant-test', $request->getHeaderLine('Authorization'));
        $this->assertStringContainsString('server-side-fallback-2026-07-01', $request->getHeaderLine('anthropic-beta'));
        $this->assertSame('claude-opus-5-5', $body['model']);
        $this->assertSame('default', $body['fallbacks']);
        $this->assertSame(['type' => 'adaptive'], $body['thinking']);
        $this->assertSame('json_schema', $body['output_config']['format']['type']);
        $this->assertSame(self::SCHEMA, $body['output_config']['format']['schema']);
        $this->assertSame('You write notes.', $body['system']);
    }

    public function test_configured_model_is_used(): void
    {
        $history = $this->fakeClaude([$this->claudeMessage(['summary' => 'x'])]);
        app(Settings::class)->set('ai', ['claude_model' => 'claude-sonnet-5-5']);

        app(ClaudeClient::class)->structured('s', 'p', self::SCHEMA);

        $this->assertSame('claude-sonnet-5-5', json_decode((string) $history[0]['request']->getBody(), true)['model']);
    }

    public function test_missing_key_is_reported_without_calling_anthropic(): void
    {
        $this->assertAiError(
            fn () => app(ClaudeClient::class)->structured('s', 'p', self::SCHEMA),
            422,
            'The Anthropic API key is not configured. An administrator must add it in Settings › AI.',
        );
    }

    public function test_refusal_is_reported(): void
    {
        $this->fakeClaude([$this->claudeMessage([], 'refusal')]);

        $this->assertAiError(
            fn () => app(ClaudeClient::class)->structured('s', 'p', self::SCHEMA),
            422,
            'Claude declined to write notes for this consultation. Write them manually.',
        );
    }

    public function test_invalid_key_maps_to_friendly_message(): void
    {
        $this->fakeClaude([new Response(401, ['Content-Type' => 'application/json'], json_encode([
            'type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key'],
        ]))]);

        $this->assertAiError(fn () => app(ClaudeClient::class)->ping(), 422, 'Anthropic rejected the API key. Check it in Settings › AI.');
    }

    public function test_rate_limit_maps_to_503(): void
    {
        $this->fakeClaude([new Response(429, ['Content-Type' => 'application/json'], json_encode([
            'type' => 'error', 'error' => ['type' => 'rate_limit_error', 'message' => 'slow down'],
        ]))]);

        $this->assertAiError(fn () => app(ClaudeClient::class)->ping(), 503, 'Claude is rate limited right now. Try again in a minute.');
    }
}
