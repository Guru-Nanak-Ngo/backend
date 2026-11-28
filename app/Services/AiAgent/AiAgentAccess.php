<?php

namespace App\Services\AiAgent;

use App\Enums\AuditEvent;
use App\Enums\UserStatus;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The AI phone agent books appointments through the staff API as a dedicated
 * service account (role "ai_agent"), authenticated with one long-lived token that
 * admins generate, rotate and revoke from settings.
 */
class AiAgentAccess
{
    public const ROLE = 'ai_agent';

    public const TOKEN_NAME = 'ai-agent';

    public const ACCOUNT_EMAIL = 'ai-agent@gurunanak.system';

    public function __construct(private AuditLogger $audit) {}

    public function account(): User
    {
        $account = User::query()->where('email', self::ACCOUNT_EMAIL)->first()
            ?? User::withoutAuditing(fn () => User::query()->create([
                'name' => 'AI Booking Agent',
                'email' => self::ACCOUNT_EMAIL,
                'password' => Str::random(64),
                'status' => UserStatus::Active,
            ]));

        if (! $account->hasRole(self::ROLE)) {
            $account->assignRole(self::ROLE);
        }

        return $account;
    }

    public function currentToken(): ?PersonalAccessToken
    {
        $account = User::query()->where('email', self::ACCOUNT_EMAIL)->first();

        return $account?->tokens()->where('name', self::TOKEN_NAME)->latest('id')->first();
    }

    /**
     * Issue a new token, revoking any previous one. Returns the plain-text token (shown once).
     */
    public function issue(User $admin, ?int $expiresInDays = null): string
    {
        return DB::transaction(function () use ($admin, $expiresInDays): string {
            $account = $this->account();
            $rotated = $account->tokens()->where('name', self::TOKEN_NAME)->delete() > 0;

            $token = $account->createToken(self::TOKEN_NAME, ['*'], $expiresInDays ? now()->addDays($expiresInDays) : null);

            $this->audit->log(AuditEvent::AiAgentTokenGenerated, $account, null, array_filter([
                'token' => '[redacted]',
                'rotated' => $rotated,
                'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
            ]), ['settings', 'security', 'ai_agent'], $admin);

            return $token->plainTextToken;
        });
    }

    public function revoke(User $admin): bool
    {
        $account = User::query()->where('email', self::ACCOUNT_EMAIL)->first();
        $revoked = $account !== null && $account->tokens()->where('name', self::TOKEN_NAME)->delete() > 0;

        if ($revoked) {
            $this->audit->log(AuditEvent::AiAgentTokenRevoked, $account, null, ['token' => '[redacted]'], ['settings', 'security', 'ai_agent'], $admin);
        }

        return $revoked;
    }

    /**
     * @return array{configured: bool, created_at: ?string, last_used_at: ?string, expires_at: ?string, expired: bool, account: ?array{name: string, email: string, status: string}}
     */
    public function status(): array
    {
        $token = $this->currentToken();
        $account = $token?->tokenable;

        return [
            'configured' => $token !== null,
            'created_at' => $token?->created_at?->toIso8601String(),
            'last_used_at' => $token?->last_used_at?->toIso8601String(),
            'expires_at' => $token?->expires_at?->toIso8601String(),
            'expired' => (bool) $token?->expires_at?->isPast(),
            'account' => $account instanceof User ? ['name' => $account->name, 'email' => $account->email, 'status' => $account->status->value] : null,
        ];
    }

    /**
     * Sanctum validation hook: the agent token ignores the global SANCTUM_EXPIRATION
     * (it has its own optional expiry) but stops working when the account is suspended.
     */
    public static function validate(PersonalAccessToken $token, bool $isValid): bool
    {
        if ($token->name !== self::TOKEN_NAME) {
            return $isValid;
        }

        $account = $token->tokenable;

        return $account instanceof User
            && $account->email === self::ACCOUNT_EMAIL
            && $account->isActive()
            && ($token->expires_at === null || $token->expires_at->isFuture());
    }
}
