<?php

namespace App\Services\Ai;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use App\Services\Settings;
use Psr\Http\Client\ClientInterface;

/**
 * Thin wrapper over the official Anthropic PHP SDK, configured from the admin "ai" settings.
 * Uses server-side refusal fallbacks so a declined request is retried on a fallback model.
 */
class ClaudeClient
{
    public const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    /**
     * @param  ClientInterface|null  $transporter  PSR-18 client override (tests)
     */
    public function __construct(private Settings $settings, private ?ClientInterface $transporter = null) {}

    public function model(): string
    {
        return (string) $this->settings->get('ai.claude_model');
    }

    /**
     * Ask Claude for JSON matching $schema.
     *
     * @param  array<string, mixed>  $schema  JSON schema (object, additionalProperties false)
     * @return array{data: array<string, mixed>, model: string}
     */
    public function structured(string $system, string $prompt, array $schema, int $maxTokens = 16000): array
    {
        $message = $this->call(fn (Client $client) => $client->beta->messages->create(
            model: $this->model(),
            maxTokens: $maxTokens,
            system: $system,
            messages: [['role' => 'user', 'content' => $prompt]],
            thinking: ['type' => 'adaptive'],
            outputConfig: [
                'effort' => 'high',
                'format' => ['type' => 'json_schema', 'schema' => $schema],
            ],
            betas: [self::FALLBACK_BETA],
            fallbacks: 'default',
        ));

        if ($message->stopReason === 'refusal') {
            throw AiException::upstream('Claude declined to write notes for this consultation. Write them manually.', 422);
        }

        if ($message->stopReason === 'max_tokens') {
            throw AiException::upstream('The notes were too long to generate in one go. Try generating the draft again.');
        }

        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $data = json_decode($block->text, true);

                if (is_array($data)) {
                    return ['data' => $data, 'model' => (string) $message->model];
                }
            }
        }

        throw AiException::upstream('Claude returned an unexpected response. Try generating the draft again.');
    }

    /**
     * Cheapest possible call to prove the key and model work.
     */
    public function ping(): string
    {
        $message = $this->call(fn (Client $client) => $client->messages->create(
            model: $this->model(),
            maxTokens: 16,
            messages: [['role' => 'user', 'content' => 'Reply with the word OK.']],
            outputConfig: ['effort' => 'low'],
        ));

        return (string) $message->model;
    }

    /**
     * @template T
     *
     * @param  callable(Client): T  $request
     * @return T
     */
    private function call(callable $request): mixed
    {
        $key = $this->settings->get('ai.anthropic_api_key');

        if (blank($key)) {
            throw AiException::notConfigured('The Anthropic API key');
        }

        $client = new Client(apiKey: $key, requestOptions: array_filter([
            'timeout' => 180.0,
            'maxRetries' => $this->transporter ? 0 : 2,
            'transporter' => $this->transporter,
        ], fn ($value) => $value !== null));

        try {
            return $request($client);
        } catch (AuthenticationException|PermissionDeniedException) {
            throw AiException::upstream('Anthropic rejected the API key. Check it in Settings › AI.', 422);
        } catch (RateLimitException) {
            throw AiException::upstream('Claude is rate limited right now. Try again in a minute.', 503);
        } catch (APIStatusException $exception) {
            throw AiException::upstream('Claude request failed ('.($exception->type?->value ?? 'error').'). Try again.');
        } catch (APIConnectionException) {
            throw AiException::upstream('Could not reach Anthropic. Check the server internet connection.', 503);
        }
    }
}
