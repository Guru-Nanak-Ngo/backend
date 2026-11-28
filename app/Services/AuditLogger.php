<?php

namespace App\Services;

use App\Enums\AuditEvent;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Writes audit log entries, enriching them with the acting user and request context.
 *
 *   app(AuditLogger::class)->log(AuditEvent::Viewed, $medicalRecord);
 */
class AuditLogger
{
    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     * @param  list<string>  $tags
     */
    public function log(
        AuditEvent $event,
        ?Model $subject = null,
        ?array $old = null,
        ?array $new = null,
        array $tags = [],
        ?User $actor = null,
    ): AuditLog {
        $actor ??= $this->currentUser();
        $request = request();
        $isHttp = $request->route() !== null;

        return AuditLog::query()->create([
            'user_id' => $actor?->getKey(),
            'user_name' => $actor?->name,
            'user_roles' => $actor?->getRoleNames()->values()->all(),
            'event' => $event,
            'auditable_type' => $subject?->getMorphClass(),
            'auditable_id' => $subject ? $this->subjectKey($subject) : null,
            'old_values' => $old ?: null,
            'new_values' => $new ?: null,
            'tags' => array_values(array_unique([...$tags, ...($isHttp ? [] : ['console'])])) ?: null,
            'ip_address' => $isHttp ? $request->ip() : null,
            'user_agent' => $isHttp ? Str::limit((string) $request->userAgent(), 509) : null,
            'request_id' => Context::get('request_id'),
            'method' => $isHttp ? $request->method() : null,
            'url' => $isHttp ? Str::limit($request->fullUrl(), 2045) : null,
        ]);
    }

    /**
     * Remove/mask sensitive attributes before they are stored.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $extraRedact
     * @return array<string, mixed>
     */
    public function sanitize(array $values, array $extraRedact = []): array
    {
        $redact = [...config('audit.redact', []), ...$extraRedact];
        $ignore = config('audit.ignore', []);

        $clean = [];
        foreach ($values as $key => $value) {
            if (in_array($key, $ignore, true)) {
                continue;
            }
            $clean[$key] = in_array($key, $redact, true) ? '[redacted]' : $value;
        }

        return $clean;
    }

    /**
     * The public identifier clients use for the subject: ULID when the model has one,
     * the name for roles/permissions, otherwise the primary key.
     */
    private function subjectKey(Model $subject): string
    {
        return (string) match (true) {
            $subject->getAttribute('ulid') !== null => $subject->getAttribute('ulid'),
            $subject instanceof Role, $subject instanceof Permission => $subject->name,
            default => $subject->getKey(),
        };
    }

    private function currentUser(): ?User
    {
        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }
}
