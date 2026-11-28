<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SyncUserRolesRequest;
use App\Http\Resources\UserResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class UserRoleController extends Controller
{
    /**
     * Replace the user's roles with the given list.
     */
    public function __invoke(SyncUserRolesRequest $request, User $user): JsonResponse
    {
        $roles = $request->input('roles');
        Gate::authorize('assignRoles', [$user, $roles]);

        if ($request->user()->is($user)) {
            return ApiResponse::error('You cannot change your own roles.', 422);
        }

        $user->syncRoles($roles);

        return ApiResponse::success(new UserResource($user->load('roles')), 'Roles updated.');
    }
}
