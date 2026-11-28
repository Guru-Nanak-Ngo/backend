<?php

namespace Tests\Feature\Models;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_updating_an_audit_log_throws(): void
    {
        $log = AuditLog::factory()->create(['url' => 'https://original.test']);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Audit logs are immutable and cannot be updated.');

        try {
            $log->update(['url' => 'https://tampered.test']);
        } finally {
            $this->assertDatabaseHas('audit_logs', ['id' => $log->id, 'url' => 'https://original.test']);
        }
    }

    public function test_deleting_an_audit_log_throws(): void
    {
        $log = AuditLog::factory()->create();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Audit logs are immutable and cannot be deleted.');

        try {
            $log->delete();
        } finally {
            $this->assertDatabaseHas('audit_logs', ['id' => $log->id]);
        }
    }

    public function test_actor_relation_resolves_soft_deleted_users(): void
    {
        $user = User::factory()->create();
        $log = AuditLog::factory()->by($user)->create();
        $user->delete();

        $this->assertTrue($log->fresh()->user->is($user));
    }
}
