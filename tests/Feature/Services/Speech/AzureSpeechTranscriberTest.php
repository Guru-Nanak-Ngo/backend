<?php

namespace Tests\Feature\Services\Speech;

use App\Services\Settings;
use App\Services\Speech\AzureSpeechTranscriber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AzureSpeechTranscriberTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(Settings::class)->set('ai', ['azure_speech_key' => 'azure-key', 'azure_speech_region' => 'southafricanorth']);
    }

    public function test_transcribes_wav_chunk_with_language_and_content_type(): void
    {
        Http::fake(['southafricanorth.stt.speech.microsoft.com/*' => Http::response([
            'RecognitionStatus' => 'Success', 'DisplayText' => 'Headache for three days.',
            'NBest' => [['Confidence' => 0.93, 'Display' => 'Headache for three days.']],
        ])]);

        $result = app(AzureSpeechTranscriber::class)->transcribe('RIFF....', 'wav', 'sw-KE');

        $this->assertSame(['text' => 'Headache for three days.', 'confidence' => 0.93, 'status' => 'Success'], $result);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'language=sw-KE')
            && str_contains($request->url(), 'format=detailed')
            && $request->hasHeader('Ocp-Apim-Subscription-Key', 'azure-key')
            && $request->hasHeader('Content-Type', 'audio/wav; codecs=audio/pcm; samplerate=16000')
            && $request->body() === 'RIFF....');
    }

    public function test_silence_returns_empty_text(): void
    {
        Http::fake(['*' => Http::response(['RecognitionStatus' => 'InitialSilenceTimeout'])]);

        $this->assertSame('', app(AzureSpeechTranscriber::class)->transcribe('x', 'ogg', 'en-KE')['text']);
    }

    public function test_rejected_key_is_reported(): void
    {
        Http::fake(['*' => Http::response('', 401)]);

        try {
            app(AzureSpeechTranscriber::class)->transcribe('x', 'wav', 'en-KE');
            $this->fail('Expected error');
        } catch (HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
            $this->assertSame('Azure Speech rejected the key. Check it in Settings › AI.', $exception->getMessage());
        }
    }

    public function test_not_configured_is_reported_without_calling_azure(): void
    {
        app(Settings::class)->set('ai', ['azure_speech_key' => null]);
        Http::fake();

        try {
            app(AzureSpeechTranscriber::class)->transcribe('x', 'wav', 'en-KE');
            $this->fail('Expected error');
        } catch (HttpException $exception) {
            $this->assertSame('Azure Speech is not configured. An administrator must add it in Settings › AI.', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_settings_test_endpoints_report_success(): void
    {
        Http::fake(['southafricanorth.api.cognitive.microsoft.com/sts/*' => Http::response('token-abc')]);
        $this->fakeClaude([$this->claudeMessage(['ok' => true])]);
        $this->actingAsRole('hospital_admin');

        $this->postJson('/api/v1/settings/ai/test-speech')->assertOk()->assertJsonPath('data.region', 'southafricanorth');
        $this->postJson('/api/v1/settings/ai/test-claude')->assertOk()->assertJsonPath('data.model', 'claude-opus-5-5');
    }

    public function test_ai_settings_hide_keys_and_are_admin_only(): void
    {
        $this->actingAsRole('hospital_admin');
        app(Settings::class)->set('ai', ['anthropic_api_key' => 'sk-ant-secret-1234']);

        $this->getJson('/api/v1/settings/ai')
            ->assertOk()
            ->assertJsonPath('data.values.anthropic_api_key', ['has_value' => true, 'preview' => '••••1234'])
            ->assertJsonPath('data.values.claude_model', 'claude-opus-5-5')
            ->assertDontSee('sk-ant-secret-1234');

        $this->actingAsRole('doctor');
        $this->getJson('/api/v1/settings/ai')->assertForbidden();
        $this->postJson('/api/v1/settings/ai/test-claude')->assertForbidden();
    }
}
