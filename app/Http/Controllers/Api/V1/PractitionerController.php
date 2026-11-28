<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StorePractitionerRequest;
use App\Http\Requests\Api\V1\UpdatePractitionerRequest;
use App\Http\Resources\PractitionerResource;
use App\Http\Responses\ApiResponse;
use App\Models\Department;
use App\Models\Practitioner;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

class PractitionerController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Practitioner::class);

        $practitioners = Practitioner::query()
            ->with(['user', 'department'])
            ->when($request->filled('department'), fn ($query) => $query->whereRelation('department', 'slug', $request->string('department')->toString()))
            ->when($request->boolean('active_only'), fn ($query) => $query->where('is_active', true))
            ->get()
            ->sortBy(fn (Practitioner $practitioner) => $practitioner->user?->name)
            ->values();

        return ApiResponse::success(PractitionerResource::collection($practitioners));
    }

    public function store(StorePractitionerRequest $request): JsonResponse
    {
        Gate::authorize('create', Practitioner::class);

        $practitioner = Practitioner::query()->create([
            ...Arr::except($request->validated(), ['user_id', 'department']),
            'user_id' => User::query()->where('ulid', $request->input('user_id'))->value('id'),
            'department_id' => Department::query()->where('slug', $request->input('department'))->value('id'),
        ]);

        return ApiResponse::created(new PractitionerResource($practitioner->refresh()->load(['user', 'department'])), 'Practitioner created.');
    }

    public function show(Practitioner $practitioner): JsonResponse
    {
        Gate::authorize('view', $practitioner);

        return ApiResponse::success(new PractitionerResource($practitioner->load([
            'user', 'department', 'schedules' => fn ($query) => $query->orderBy('day_of_week')->orderBy('start_time'),
        ])));
    }

    public function update(UpdatePractitionerRequest $request, Practitioner $practitioner): JsonResponse
    {
        Gate::authorize('update', $practitioner);

        $data = Arr::except($request->validated(), ['department']);

        if ($request->filled('department')) {
            $data['department_id'] = Department::query()->where('slug', $request->input('department'))->value('id');
        }

        $practitioner->update($data);

        return ApiResponse::success(new PractitionerResource($practitioner->load(['user', 'department'])), 'Practitioner updated.');
    }
}
