<?php

namespace App\Listeners;

use App\Enums\AuditEvent;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;

/**
 * Writes login, failed login and logout events to the audit log.
 * Registered automatically by Laravel's event discovery (handle* methods).
 */
class RecordAuthenticationEvents
{
    public function __construct(private AuditLogger $logger) {}

    public function handleLogin(Login $event): void
    {
        if ($event->user instanceof User) {
            $this->logger->log(AuditEvent::Login, $event->user, actor: $event->user, tags: ['auth']);
        }
    }

    public function handleFailed(Failed $event): void
    {
        $user = $event->user instanceof User ? $event->user : null;

        $this->logger->log(
            AuditEvent::LoginFailed,
            $user,
            new: ['email' => $event->credentials['email'] ?? null],
            tags: ['auth', 'security'],
            actor: $user,
        );
    }

    public function handleLogout(Logout $event): void
    {
        if ($event->user instanceof User) {
            $this->logger->log(AuditEvent::Logout, $event->user, actor: $event->user, tags: ['auth']);
        }
    }
}
