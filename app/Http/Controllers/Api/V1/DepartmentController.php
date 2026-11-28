<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreDepartmentRequest;
use App\Http\Requests\Api\V1\UpdateDepartmentRequest;
use App\Http\Resources\DepartmentResource;
use App\Http\Responses\ApiResponse;
use App\Models\Department;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class DepartmentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('departments.view');

        $departments = Department::query()
            ->withCount('practitioners')
            ->when($request->boolean('active_only'), fn ($query) => $query->where('is_active', true))
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return ApiResponse::success(DepartmentResource::collection($departments));
    }

    public function store(StoreDepartmentRequest $request): JsonResponse
    {
        Gate::authorize('departments.manage');

        $department = Department::query()->create($request->validated());

        return ApiResponse::created(new DepartmentResource($department->refresh()), 'Department created.');
    }

    public function show(Department $department): JsonResponse
    {
        Gate::authorize('departments.view');

        return ApiResponse::success(new DepartmentResource($department->loadCount('practitioners')));
    }

    public function update(UpdateDepartmentRequest $request, Department $department): JsonResponse
    {
        Gate::authorize('departments.manage');

        $department->update($request->validated());

        return ApiResponse::success(new DepartmentResource($department), 'Department updated.');
    }

    public function destroy(Department $department): JsonResponse
    {
        Gate::authorize('departments.manage');

        if ($department->practitioners()->exists()) {
            return ApiResponse::error('This department has practitioners. Deactivate it instead (is_active: false).', 422);
        }

        $department->delete();

        return ApiResponse::success(null, 'Department deleted.');
    }
}
