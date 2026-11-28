<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AuditEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\IndexUserRequest;
use App\Http\Requests\Api\V1\StoreUserRequest;
use App\Http\Requests\Api\V1\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class UserController extends Controller
{
    public function index(IndexUserRequest $request): JsonResponse
    {
        Gate::authorize('viewAny', User::class);

        $users = User::query()
            ->with('roles')
            ->when($request->filled('search'), function ($query) use ($request): void {
                $term = '%'.addcslashes($request->string('search')->toString(), '%_\\').'%';
                $query->where(fn ($inner) => $inner
                    ->where('name', 'like', $term)
                    ->orWhere('email', 'like', $term)
                    ->orWhere('phone', 'like', $term)
                    ->orWhere('employee_no', 'like', $term));
            })
            ->when($request->filled('role'), fn ($query) => $query->role($request->string('role')->toString()))
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')->toString()))
            ->orderBy($request->input('sort', 'created_at'), $request->input('direction', 'desc'))
            ->orderBy('id')
            ->paginate($request->integer('per_page', 15));

        return ApiResponse::success(UserResource::collection($users));
    }

    public function store(StoreUserRequest $request, AuditLogger $audit): JsonResponse
    {
        $roles = $request->input('roles');
        Gate::authorize('create', User::class);
        Gate::authorize('assignRoles', [User::class, null, $roles]);

        $user = DB::transaction(function () use ($request, $roles, $audit): User {
            $user = User::query()->create($request->safe()->except(['roles']));
            $user->syncRoles($roles);
            $audit->log(AuditEvent::RolesChanged, $user, ['roles' => []], ['roles' => collect($roles)->sort()->values()->all()], ['security', 'rbac']);

            return $user;
        });

        return ApiResponse::created(new UserResource($user->load('roles')), 'User created.');
    }

    public function show(User $user): JsonResponse
    {
        Gate::authorize('view', $user);

        return ApiResponse::success(new UserResource($user->load('roles')));
    }

    public function update(UpdateUserRequest $request, User $user): JsonResponse
    {
        Gate::authorize('update', $user);

        $user->update($request->validated());

        if ($request->has('password')) {
            $user->tokens()->delete();
        }

        return ApiResponse::success(new UserResource($user->load('roles')), 'User updated.');
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        Gate::authorize('delete', $user);

        if ($request->user()->is($user)) {
            return ApiResponse::error('You cannot delete your own account.', 422);
        }

        DB::transaction(function () use ($user): void {
            $user->tokens()->delete();
            $user->delete();
        });

        return ApiResponse::success(null, 'User deleted.');
    }
}
