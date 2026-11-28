<?php

namespace App\Concerns;

use App\Enums\AuditEvent;
use App\Services\AuditLogger;
use Illuminate\Database\Eloquent\Model;

/**
 * Records created/updated/deleted/restored events of a model in the audit log.
 *
 * Models may define:
 *   protected array $auditRedact = ['national_id'];   // stored as "[redacted]"
 *   protected array $auditExclude = ['view_count'];   // never logged
 *
 * Use Model::withoutAuditing(fn () => ...) for bulk/system operations.
 *
 * @mixin Model
 */
trait Auditable
{
    protected static bool $auditingDisabled = false;

    public static function bootAuditable(): void
    {
        static::created(fn (Model $model) => $model->writeAudit(AuditEvent::Created, null, $model->getAttributes()));

        static::updated(function (Model $model): void {
            $changes = $model->getChanges();
            $old = array_intersect_key($model->getRawOriginal(), $changes);
            $model->writeAudit(AuditEvent::Updated, $old, $changes);
        });

        static::deleted(function (Model $model): void {
            $isForce = ! method_exists($model, 'isForceDeleting') || $model->isForceDeleting();
            $model->writeAudit($isForce ? AuditEvent::ForceDeleted : AuditEvent::Deleted, null, null, force: true);
        });

        if (method_exists(static::class, 'restored')) {
            static::restored(fn (Model $model) => $model->writeAudit(AuditEvent::Restored, null, null, force: true));
        }
    }

    /**
     * Run the callback without writing model audit entries.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withoutAuditing(callable $callback): mixed
    {
        $previous = static::$auditingDisabled;
        static::$auditingDisabled = true;

        try {
            return $callback();
        } finally {
            static::$auditingDisabled = $previous;
        }
    }

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     */
    protected function writeAudit(AuditEvent $event, ?array $old, ?array $new, bool $force = false): void
    {
        if (static::$auditingDisabled) {
            return;
        }

        $logger = app(AuditLogger::class);
        $exclude = array_flip([...($this->auditExclude ?? []), $this->getKeyName(), 'deleted_at']);
        $redact = $this->auditRedact ?? [];

        $old = $old === null ? null : $logger->sanitize(array_diff_key($old, $exclude), $redact);
        $new = $new === null ? null : $logger->sanitize(array_diff_key($new, $exclude), $redact);

        if (! $force && empty($old) && empty($new)) {
            return;
        }

        $logger->log($event, $this, $old, $new);
    }
}
