<?php

namespace Tests\Feature\Http\Controllers\Api\V1;

use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\Patient;
use App\Models\Practitioner;
use App\Models\User;
use App\Services\AiAgent\AiAgentAccess;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AiAgentTokenTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-29 12:00'));
        $this->admin = $this->userWithRole('hospital_admin');
    }

    private function generate(array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/settings/ai-agent/token', $body);
    }

    /**
     * Call the API exactly like the agent does: with the bearer token, no session.
     */
    private function asAgent(string $token, string $method, string $uri, array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->json($method, $uri, $body);
    }

    public function test_admin_generates_a_token_shown_once(): void
    {
        $response = $this->generate()
            ->assertCreated()
            ->assertJsonPath('message', 'AI agent token generated. Copy this token now: it will not be shown again.')
            ->assertJsonPath('data.configured', true)
            ->assertJsonPath('data.expires_at', null)
            ->assertJsonPath('data.account.name', 'AI Booking Agent')
            ->assertJsonPath('data.usage.header', 'Authorization: Bearer <token>');

        $this->assertNotEmpty($response->json('data.token'));
        $this->getJson('/api/v1/settings/ai-agent/token')->assertOk()->assertJsonMissingPath('data.token')->assertJsonPath('data.configured', true);
    }

    public function test_token_authenticates_as_the_agent_service_account(): void
    {
        $token = $this->generate()->json('data.token');

        $this->asAgent($token, 'GET', '/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.user.email', AiAgentAccess::ACCOUNT_EMAIL)
            ->assertJsonPath('data.roles', ['ai_agent']);
    }

    public function test_agent_books_an_appointment_for_a_new_caller(): void
    {
        $department = Department::factory()->create(['slug' => 'general-opd']);
        Practitioner::factory()->for($department)->workingDays([1, 2], '08:00', '10:00')->create();
        $token = $this->generate()->json('data.token');

        $response = $this->asAgent($token, 'POST', '/api/v1/appointments', [
            'patient' => ['first_name' => 'Juma', 'last_name' => 'Hassan', 'phone' => '0722 111 222', 'date_of_birth' => '1985-02-01'],
            'department' => 'general-opd',
            'start_at' => '2026-11-30T08:00:00+03:00',
            'reason' => 'Cough for a week',
        ])->assertCreated()->assertJsonPath('data.channel', 'ai_agent');

        $appointment = Appointment::query()->where('ulid', $response->json('data.id'))->sole();
        $this->assertSame(AiAgentAccess::ACCOUNT_EMAIL, $appointment->bookedBy->email);
        $this->assertSame('ai_agent', Patient::query()->sole()->source->value);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function outsideAgentScope(): array
    {
        return [
            'visits' => ['GET', '/api/v1/visits'],
            'settings' => ['GET', '/api/v1/settings/hospital'],
            'lab worklist' => ['GET', '/api/v1/lab-orders'],
            'own token management' => ['POST', '/api/v1/settings/ai-agent/token'],
        ];
    }

    #[DataProvider('outsideAgentScope')]
    public function test_agent_token_is_limited_to_booking(string $method, string $uri): void
    {
        $token = $this->generate()->json('data.token');

        $this->asAgent($token, $method, $uri)->assertForbidden();
    }

    public function test_token_outlives_the_normal_seven_day_login_expiry(): void
    {
        $token = $this->generate()->json('data.token');
        $this->travel(90)->days();

        $this->asAgent($token, 'GET', '/api/v1/auth/me')->assertOk();
    }

    public function test_token_with_expiry_stops_working_after_it(): void
    {
        $token = $this->generate(['expires_in_days' => 30])->assertJsonPath('data.expires_at', '2026-12-29T12:00:00+03:00')->json('data.token');

        $this->travel(29)->days();
        $this->asAgent($token, 'GET', '/api/v1/auth/me')->assertOk();
        $this->travel(2)->days();
        $this->asAgent($token, 'GET', '/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_regenerating_rotates_and_invalidates_the_old_token(): void
    {
        $old = $this->generate()->json('data.token');

        $new = $this->generate()
            ->assertJsonPath('message', 'New AI agent token generated. The previous token no longer works. Copy this token now: it will not be shown again.')
            ->json('data.token');

        $this->asAgent($old, 'GET', '/api/v1/auth/me')->assertUnauthorized();
        $this->asAgent($new, 'GET', '/api/v1/auth/me')->assertOk();
    }

    public function test_revoking_cuts_the_agent_off(): void
    {
        $token = $this->generate()->json('data.token');

        $this->deleteJson('/api/v1/settings/ai-agent/token')
            ->assertOk()
            ->assertJsonPath('message', 'AI agent token revoked. The agent can no longer book appointments.')
            ->assertJsonPath('data.configured', false);

        $this->asAgent($token, 'GET', '/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_revoking_without_a_token_returns_404(): void
    {
        $this->actingAs($this->admin, 'sanctum')->deleteJson('/api/v1/settings/ai-agent/token')
            ->assertNotFound()
            ->assertJsonPath('message', 'There is no AI agent token to revoke.');
    }

    public function test_suspending_the_service_account_disables_the_token(): void
    {
        $token = $this->generate()->json('data.token');
        User::query()->where('email', AiAgentAccess::ACCOUNT_EMAIL)->sole()->update(['status' => 'suspended']);

        $this->asAgent($token, 'GET', '/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_status_shows_last_used_time(): void
    {
        $token = $this->generate()->json('data.token');
        $this->asAgent($token, 'GET', '/api/v1/auth/me')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/settings/ai-agent/token')
            ->assertOk()
            ->assertJsonPath('data.last_used_at', '2026-11-29T12:00:00+03:00');
    }

    public function test_generation_and_revocation_are_audited_without_the_token(): void
    {
        $token = $this->generate(['expires_in_days' => 7])->json('data.token');
        $this->generate();
        $this->deleteJson('/api/v1/settings/ai-agent/token')->assertOk();

        $logs = AuditLog::query()->whereIn('event', ['ai_agent_token_generated', 'ai_agent_token_revoked'])->orderBy('id')->get();
        $this->assertSame(['ai_agent_token_generated', 'ai_agent_token_generated', 'ai_agent_token_revoked'], $logs->pluck('event')->map->value->all());
        $this->assertTrue($logs[1]->new_values['rotated']);
        $this->assertSame($this->admin->id, $logs[0]->user_id);
        $this->assertStringNotContainsString(explode('|', $token)[1], $logs->toJson());
    }

    public function test_expiry_must_be_between_one_and_730_days(): void
    {
        $this->generate(['expires_in_days' => 0])->assertUnprocessable()->assertJsonValidationErrors(['expires_in_days']);
        $this->generate(['expires_in_days' => 731])->assertUnprocessable()->assertJsonValidationErrors(['expires_in_days']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonAdmins(): array
    {
        return ['doctor' => ['doctor'], 'receptionist' => ['receptionist'], 'nurse' => ['nurse']];
    }

    #[DataProvider('nonAdmins')]
    public function test_only_settings_admins_manage_the_token(string $role): void
    {
        $this->actingAsRole($role);

        $this->postJson('/api/v1/settings/ai-agent/token')->assertForbidden();
        $this->getJson('/api/v1/settings/ai-agent/token')->assertForbidden();
        $this->deleteJson('/api/v1/settings/ai-agent/token')->assertForbidden();
    }

    public function test_ordinary_staff_tokens_still_expire_after_seven_days(): void
    {
        $doctor = $this->userWithRole('doctor');
        $token = $doctor->createToken('mobile')->plainTextToken;
        $this->travel(8)->days();

        $this->asAgent($token, 'GET', '/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_demo_seed_creates_the_service_account_without_a_password_login(): void
    {
        $this->seed(DemoUserSeeder::class);

        $this->assertTrue(User::query()->where('email', AiAgentAccess::ACCOUNT_EMAIL)->sole()->hasRole('ai_agent'));
        $this->assertFalse(User::query()->where('email', 'ai.agent@gurunanak.test')->exists());
        $this->postJson('/api/v1/auth/login', ['email' => AiAgentAccess::ACCOUNT_EMAIL, 'password' => 'password', 'device_name' => 'test'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }
}
