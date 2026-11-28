<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpdateUserStatusRequest;
use App\Http\Resources\UserResource;
use App\Http\Responses\ApiResponse;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class UserStatusController extends Controller
{
    /**
     * Activate or suspend an account. Suspending revokes every token immediately.
     */
    public function __invoke(UpdateUserStatusRequest $request, User $user): JsonResponse
    {
        Gate::authorize('updateStatus', $user);

        if ($request->user()->is($user)) {
            return ApiResponse::error('You cannot change the status of your own account.', 422);
        }

        $status = UserStatus::from($request->string('status')->toString());
        $user->update(['status' => $status]);

        if ($status === UserStatus::Suspended) {
            $user->tokens()->delete();
        }

        return ApiResponse::success(new UserResource($user->load('roles')), "User {$status->value}.");
    }
}
