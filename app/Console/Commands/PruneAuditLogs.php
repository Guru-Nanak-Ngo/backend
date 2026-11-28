<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('audit:prune {--days= : Override AUDIT_RETENTION_DAYS} {--force : Skip confirmation}')]
#[Description('Permanently delete audit logs older than the retention period (disabled unless configured)')]
class PruneAuditLogs extends Command
{
    /**
     * The minimum retention we allow, to prevent accidental wipes (1 year).
     */
    public const MINIMUM_DAYS = 365;

    public function handle(): int
    {
        $days = $this->option('days') ?? config('audit.retention_days');

        if ($days === null || $days === '') {
            $this->components->warn('Audit pruning is disabled. Set AUDIT_RETENTION_DAYS or pass --days.');

            return self::SUCCESS;
        }

        $days = (int) $days;

        if ($days < self::MINIMUM_DAYS) {
            $this->components->error('Retention must be at least '.self::MINIMUM_DAYS.' days.');

            return self::FAILURE;
        }

        $cutoff = now()->subDays($days);

        if (! $this->option('force') && ! $this->confirm("Delete audit logs created before {$cutoff->toDateString()}?")) {
            return self::FAILURE;
        }

        $deleted = DB::table('audit_logs')->where('created_at', '<', $cutoff)->delete();

        $this->components->info("Pruned {$deleted} audit log entries older than {$days} days.");

        return self::SUCCESS;
    }
}
