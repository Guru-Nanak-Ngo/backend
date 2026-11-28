<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AuditEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpdateSettingsRequest;
use App\Http\Responses\ApiResponse;
use App\Services\Ai\ClaudeClient;
use App\Services\AiAgent\AiAgentAccess;
use App\Services\AuditLogger;
use App\Services\Mpesa\DarajaClient;
use App\Services\Mpesa\MpesaException;
use App\Services\Settings;
use App\Services\Speech\AzureSpeechTranscriber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class SettingsController extends Controller
{
    public function __construct(private Settings $settings) {}

    /**
     * Every group the caller may view.
     */
    public function index(Request $request): JsonResponse
    {
        $groups = collect($this->settings->schema())
            ->filter(fn (array $group) => $request->user()->can($group['view']))
            ->map(fn (array $group, string $name) => [
                'label' => $group['label'],
                'can_update' => $request->user()->can($group['update']),
                'values' => $this->settings->present($name),
            ]);

        return ApiResponse::success($groups);
    }

    public function show(Request $request, string $group): JsonResponse
    {
        $definition = $this->groupOrFail($group);
        Gate::authorize($definition['view']);

        return ApiResponse::success($this->payload($request, $group));
    }

    public function update(UpdateSettingsRequest $request, string $group, AuditLogger $audit): JsonResponse
    {
        $definition = $this->groupOrFail($group);
        Gate::authorize($definition['update']);

        $before = $this->settings->group($group);
        $changed = $this->settings->set($group, $request->validated(), $request->user()->id);

        if ($changed !== []) {
            $after = $this->settings->group($group);
            $audit->log(
                AuditEvent::SettingsChanged,
                null,
                ['group' => $group, ...$this->auditValues($group, $before, $changed)],
                ['group' => $group, ...$this->auditValues($group, $after, $changed)],
                ['settings', ...(in_array($group, ['billing', 'mpesa'], true) ? ['payments'] : [])],
            );
        }

        return ApiResponse::success(
            $this->payload($request, $group),
            $changed === [] ? 'No changes.' : 'Settings saved.',
        );
    }

    /**
     * Verify the M-Pesa credentials by requesting a Daraja OAuth token.
     */
    public function testMpesa(DarajaClient $daraja): JsonResponse
    {
        Gate::authorize('settings.manage_payments');

        try {
            $daraja->accessToken(fresh: true);
        } catch (MpesaException $exception) {
            return ApiResponse::error($exception->getMessage(), 422);
        }

        return ApiResponse::success([
            'environment' => $this->settings->get('mpesa.environment'),
            'connected' => true,
        ], 'Connected to Safaricom Daraja successfully.');
    }

    public function testClaude(ClaudeClient $claude): JsonResponse
    {
        Gate::authorize('settings.update');

        $model = $claude->ping();

        return ApiResponse::success(['connected' => true, 'model' => $model], 'Connected to Claude successfully.');
    }

    public function testSpeech(AzureSpeechTranscriber $speech): JsonResponse
    {
        Gate::authorize('settings.update');

        return ApiResponse::success(['connected' => true, 'region' => $speech->ping()], 'Connected to Azure Speech successfully.');
    }

    /**
     * Issue a new callback URL (invalidates the old one). Update it in Daraja afterwards.
     */
    public function rotateMpesaCallbackToken(Request $request, AuditLogger $audit): JsonResponse
    {
        Gate::authorize('settings.manage_payments');

        $this->settings->rotateMpesaCallbackToken($request->user()->id);
        $audit->log(AuditEvent::SettingsChanged, null, null, ['group' => 'mpesa', 'callback_token' => '[redacted]'], ['settings', 'payments']);

        return ApiResponse::success(['callback_url' => $this->settings->mpesaCallbackUrl()], 'Callback URL rotated.');
    }

    /**
     * AI phone agent access token: status only, the token itself is never shown again.
     */
    public function aiAgentToken(AiAgentAccess $agent): JsonResponse
    {
        Gate::authorize('settings.update');

        return ApiResponse::success($agent->status());
    }

    /**
     * Generate (or rotate) the AI agent token. The plain-text token is returned once.
     */
    public function generateAiAgentToken(Request $request, AiAgentAccess $agent): JsonResponse
    {
        Gate::authorize('settings.update');
        $data = $request->validate(['expires_in_days' => ['nullable', 'integer', 'min:1', 'max:730']]);

        $rotating = $agent->currentToken() !== null;
        $token = $agent->issue($request->user(), $data['expires_in_days'] ?? null);

        return ApiResponse::created([
            'token' => $token,
            ...$agent->status(),
            'usage' => [
                'base_url' => url('/api/v1'),
                'header' => 'Authorization: Bearer <token>',
            ],
        ], $rotating
            ? 'New AI agent token generated. The previous token no longer works. Copy this token now: it will not be shown again.'
            : 'AI agent token generated. Copy this token now: it will not be shown again.');
    }

    public function revokeAiAgentToken(Request $request, AiAgentAccess $agent): JsonResponse
    {
        Gate::authorize('settings.update');

        return $agent->revoke($request->user())
            ? ApiResponse::success($agent->status(), 'AI agent token revoked. The agent can no longer book appointments.')
            : ApiResponse::error('There is no AI agent token to revoke.', 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function groupOrFail(string $group): array
    {
        abort_unless($this->settings->hasGroup($group), 404);

        return $this->settings->groupSchema($group);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Request $request, string $group): array
    {
        $definition = $this->settings->groupSchema($group);

        return [
            'group' => $group,
            'label' => $definition['label'],
            'can_update' => $request->user()->can($definition['update']),
            'values' => $this->settings->present($group),
            'schema' => $this->settings->presentSchema($group),
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $changed
     * @return array<string, mixed>
     */
    private function auditValues(string $group, array $values, array $changed): array
    {
        $result = [];
        foreach ($changed as $key) {
            $isSecret = $this->settings->keySchema($group, $key)['secret'] ?? false;
            $result[$key] = $isSecret ? '[redacted]' : $values[$key];
        }

        return $result;
    }
}
