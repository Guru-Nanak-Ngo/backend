<?php

namespace App\Console\Commands;

use App\Services\RbacMatrix;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('rbac:sync')]
#[Description('Sync roles and permissions in the database with config/rbac.php')]
class SyncRbacMatrix extends Command
{
    public function handle(RbacMatrix $matrix): int
    {
        $result = $matrix->sync();

        $this->components->info(sprintf(
            'RBAC synced: %d roles, %d permissions created, %d stale permissions removed.',
            $result['roles_synced'],
            $result['permissions_created'],
            $result['permissions_deleted'],
        ));

        return self::SUCCESS;
    }
}
