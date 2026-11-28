<?php

namespace App\Services\Speech;

use App\Services\Ai\AiException;
use App\Services\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Azure AI Speech "short audio" REST transcription (≤ 60 s per request).
 * https://learn.microsoft.com/azure/ai-services/speech-service/rest-speech-to-text-short
 */
class AzureSpeechTranscriber
{
    public const CONTENT_TYPES = [
        'wav' => 'audio/wav; codecs=audio/pcm; samplerate=16000',
        'ogg' => 'audio/ogg; codecs=opus',
    ];

    public function __construct(private Settings $settings) {}

    /**
     * @return array{text: string, confidence: ?float, status: string}
     */
    public function transcribe(string $audio, string $format, string $language): array
    {
        $response = $this->send(fn (string $key, string $region) => Http::withHeaders([
            'Ocp-Apim-Subscription-Key' => $key,
            'Accept' => 'application/json',
        ])
            ->withBody($audio, self::CONTENT_TYPES[$format])
            ->timeout(60)
            ->post("https://{$region}.stt.speech.microsoft.com/speech/recognition/conversation/cognitiveservices/v1?".http_build_query([
                'language' => $language,
                'format' => 'detailed',
                'profanity' => 'raw',
            ])));

        if ($response->status() === 401 || $response->status() === 403) {
            throw AiException::upstream('Azure Speech rejected the key. Check it in Settings › AI.', 422);
        }

        if (! $response->successful()) {
            throw AiException::upstream('Transcription failed. The app will retry this audio chunk.');
        }

        $status = (string) $response->json('RecognitionStatus');

        // Silence or unintelligible audio is not an error: just no words.
        if ($status !== 'Success') {
            return ['text' => '', 'confidence' => null, 'status' => $status];
        }

        return [
            'text' => trim((string) ($response->json('NBest.0.Display') ?? $response->json('DisplayText'))),
            'confidence' => $response->json('NBest.0.Confidence'),
            'status' => $status,
        ];
    }

    /**
     * Prove the key and region work by issuing an access token.
     */
    public function ping(): string
    {
        $response = $this->send(fn (string $key, string $region) => Http::withHeaders(['Ocp-Apim-Subscription-Key' => $key])
            ->timeout(15)
            ->withBody('', 'application/x-www-form-urlencoded')
            ->post("https://{$region}.api.cognitive.microsoft.com/sts/v1.0/issueToken"));

        if (! $response->successful() || blank($response->body())) {
            throw AiException::upstream('Azure rejected the Speech key or region. Check them in Settings › AI.', 422);
        }

        return (string) $this->settings->get('ai.azure_speech_region');
    }

    /**
     * @param  callable(string, string): Response  $request
     */
    private function send(callable $request): Response
    {
        $key = $this->settings->get('ai.azure_speech_key');
        $region = $this->settings->get('ai.azure_speech_region');

        if (blank($key) || blank($region)) {
            throw AiException::notConfigured('Azure Speech');
        }

        try {
            return $request($key, $region);
        } catch (ConnectionException) {
            throw AiException::upstream('Could not reach Azure Speech. Check the server internet connection.', 503);
        }
    }
}
