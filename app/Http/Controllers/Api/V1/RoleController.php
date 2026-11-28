<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AuditEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SyncRolePermissionsRequest;
use App\Http\Resources\RoleResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\RbacMatrix;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Role;

class RoleController extends Controller
{
    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', Role::class);

        $roles = Role::query()->with('permissions')->orderBy('id')->get();
        $this->attachUserCounts($roles);

        return ApiResponse::success(RoleResource::collection($roles)->resolve());
    }

    public function show(Role $role): JsonResponse
    {
        Gate::authorize('viewAny', Role::class);

        $this->attachUserCounts(collect([$role->load('permissions')]));

        return ApiResponse::success(new RoleResource($role));
    }

    /**
     * The full role × permission grid, ready for an admin matrix screen.
     */
    public function matrix(RbacMatrix $matrix): JsonResponse
    {
        Gate::authorize('viewAny', Role::class);

        $roles = Role::query()->with('permissions')->orderBy('id')->get();

        return ApiResponse::success([
            'modules' => $matrix->modules(),
            'roles' => $roles->map(fn (Role $role) => [
                'name' => $role->name,
                'label' => $matrix->roles()[$role->name]['label'] ?? $role->name,
                'permissions' => $role->permissions->pluck('name')->sort()->values(),
            ]),
        ]);
    }

    /**
     * Replace a role's permissions. Note: `php artisan rbac:sync` resets system
     * roles to config/rbac.php, so permanent changes belong in that file.
     */
    public function updatePermissions(SyncRolePermissionsRequest $request, Role $role, AuditLogger $audit): JsonResponse
    {
        $permissions = $request->input('permissions');
        Gate::authorize('update', [$role, $permissions]);

        $previous = $role->permissions->pluck('name')->sort()->values()->all();
        $role->syncPermissions($permissions);
        $audit->log(
            AuditEvent::PermissionsChanged,
            $role,
            ['permissions' => $previous],
            ['permissions' => collect($permissions)->sort()->values()->all()],
            ['security', 'rbac'],
        );
        $this->attachUserCounts(collect([$role->load('permissions')]));

        return ApiResponse::success(new RoleResource($role), 'Role permissions updated.');
    }

    /**
     * Count staff per role directly on the pivot table. Spatie's Role::users()
     * resolves the model from the default guard, which is "sanctum" during API
     * requests and has no user provider, so withCount('users') cannot be used.
     *
     * @param  Collection<int, Role>  $roles
     */
    private function attachUserCounts(Collection $roles): void
    {
        $counts = DB::table(config('permission.table_names.model_has_roles'))
            ->where('model_type', (new User)->getMorphClass())
            ->whereIn(config('permission.column_names.role_pivot_key') ?? 'role_id', $roles->map(fn (Role $role) => $role->getKey())->all())
            ->selectRaw('role_id, count(*) as aggregate')
            ->groupBy('role_id')
            ->pluck('aggregate', 'role_id');

        $roles->each(fn (Role $role) => $role->setAttribute('users_count', (int) ($counts[$role->getKey()] ?? 0)));
    }
}
