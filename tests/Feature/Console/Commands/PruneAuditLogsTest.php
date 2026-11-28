<?php

namespace Tests\Feature\Console\Commands;

use App\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PruneAuditLogsTest extends TestCase
{
    use RefreshDatabase;

    public function test_does_nothing_when_retention_is_not_configured(): void
    {
        config(['audit.retention_days' => null]);
        $this->travelTo(now()->subYears(20));
        AuditLog::factory()->create();
        $this->travelBack();

        $this->artisan('audit:prune', ['--force' => true])
            ->expectsOutputToContain('Audit pruning is disabled.')
            ->assertSuccessful();

        $this->assertSame(1, AuditLog::count());
    }

    public function test_refuses_retention_shorter_than_one_year(): void
    {
        AuditLog::factory()->create();

        $this->artisan('audit:prune', ['--days' => 30, '--force' => true])
            ->expectsOutputToContain('Retention must be at least 365 days.')
            ->assertFailed();

        $this->assertSame(1, AuditLog::count());
    }

    public function test_deletes_only_entries_older_than_retention(): void
    {
        $this->travelTo(now()->subDays(800));
        AuditLog::factory()->create();
        $this->travelBack();
        $this->travelTo(now()->subDays(100));
        $recent = AuditLog::factory()->create();
        $this->travelBack();

        $this->artisan('audit:prune', ['--days' => 730, '--force' => true])
            ->expectsOutputToContain('Pruned 1 audit log entries older than 730 days.')
            ->assertSuccessful();

        $this->assertSame([$recent->id], AuditLog::query()->pluck('id')->all());
    }

    public function test_aborts_when_confirmation_is_declined(): void
    {
        $this->travelTo(now()->subDays(800));
        AuditLog::factory()->create();
        $this->travelBack();

        $this->artisan('audit:prune', ['--days' => 730])
            ->expectsConfirmation('Delete audit logs created before '.now()->subDays(730)->toDateString().'?', 'no')
            ->assertFailed();

        $this->assertSame(1, AuditLog::count());
    }
}
