<?php

namespace Database\Seeders;

use App\Services\RbacMatrix;
use Illuminate\Database\Seeder;

class RolePermissionSeeder extends Seeder
{
    /**
     * Sync roles & permissions from config/rbac.php (safe to re-run).
     */
    public function run(RbacMatrix $matrix): void
    {
        $matrix->sync();
    }
}
