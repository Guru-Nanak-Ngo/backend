<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Services\RbacMatrix;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Role;

class PermissionController extends Controller
{
    /**
     * All permissions, grouped by module.
     */
    public function __invoke(RbacMatrix $matrix): JsonResponse
    {
        Gate::authorize('viewAny', Role::class);

        $grouped = collect($matrix->modules())
            ->map(fn (array $actions, string $module) => [
                'module' => $module,
                'permissions' => array_map(fn (string $action) => "{$module}.{$action}", $actions),
            ])
            ->values();

        return ApiResponse::success($grouped);
    }
}
