<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Enums\AuditEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Auth\ChangePasswordRequest;
use App\Http\Requests\Api\V1\Auth\LoginRequest;
use App\Http\Resources\UserResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    /**
     * Exchange credentials for a personal access token (web & mobile).
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $credentials = $request->only('email', 'password');

        if (! Auth::guard('web')->validate($credentials)) {
            event(new Failed('sanctum', User::query()->where('email', $credentials['email'])->first(), [
                'email' => $credentials['email'],
            ]));

            throw ValidationException::withMessages([
                'email' => [__('auth.failed')],
            ]);
        }

        /** @var User $user */
        $user = User::query()->where('email', $credentials['email'])->firstOrFail();

        if (! $user->isActive()) {
            return ApiResponse::error('Your account is suspended. Contact the hospital administrator.', 403);
        }

        $user->forceFill([
            'last_login_at' => now(),
            'last_login_ip' => $request->ip(),
        ])->saveQuietly();

        $expirationMinutes = config('sanctum.expiration');
        $token = $user->createToken(
            $request->string('device_name')->toString(),
            ['*'],
            $expirationMinutes ? now()->addMinutes((int) $expirationMinutes) : null,
        );

        event(new Login('sanctum', $user, false));

        return ApiResponse::success([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
            ...$this->profile($user),
        ], 'Logged in successfully.');
    }

    /**
     * The authenticated user's profile, roles and flat permission list.
     */
    public function me(Request $request): JsonResponse
    {
        return ApiResponse::success($this->profile($request->user()));
    }

    /**
     * Revoke the token used for this request (this device only).
     */
    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->currentToken($request)?->delete();

        event(new Logout('sanctum', $user));

        return ApiResponse::success(null, 'Logged out successfully.');
    }

    /**
     * Revoke every token the user owns (all devices).
     */
    public function logoutAll(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->tokens()->delete();

        event(new Logout('sanctum', $user));

        return ApiResponse::success(null, 'Logged out from all devices.');
    }

    /**
     * Change the password and revoke all other device tokens.
     */
    public function changePassword(ChangePasswordRequest $request, AuditLogger $audit): JsonResponse
    {
        $user = $request->user();
        User::withoutAuditing(fn () => $user->update(['password' => $request->string('password')->toString()]));
        $audit->log(AuditEvent::PasswordChanged, $user, tags: ['auth', 'security']);

        $currentTokenId = $this->currentToken($request)?->getKey();
        $user->tokens()->when($currentTokenId, fn ($query) => $query->whereKeyNot($currentTokenId))->delete();

        return ApiResponse::success(null, 'Password changed. Other devices have been logged out.');
    }

    /**
     * @return array{user: array<string, mixed>, roles: list<string>, permissions: list<string>}
     */
    private function profile(User $user): array
    {
        $user->loadMissing('roles');

        return [
            'user' => (new UserResource($user))->resolve(),
            'roles' => $user->getRoleNames()->values()->all(),
            'permissions' => $user->getAllPermissions()->pluck('name')->sort()->values()->all(),
        ];
    }

    private function currentToken(Request $request): ?PersonalAccessToken
    {
        $token = $request->user()->currentAccessToken();

        return $token instanceof PersonalAccessToken ? $token : null;
    }
}
