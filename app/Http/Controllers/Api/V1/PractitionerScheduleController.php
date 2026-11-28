<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreScheduleRequest;
use App\Http\Resources\ScheduleResource;
use App\Http\Responses\ApiResponse;
use App\Models\Practitioner;
use App\Models\PractitionerSchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class PractitionerScheduleController extends Controller
{
    public function index(Practitioner $practitioner): JsonResponse
    {
        Gate::authorize('schedules.view');

        return ApiResponse::success(ScheduleResource::collection(
            $practitioner->schedules()->orderBy('day_of_week')->orderBy('start_time')->get()
        ));
    }

    public function store(StoreScheduleRequest $request, Practitioner $practitioner): JsonResponse
    {
        Gate::authorize('manageSchedule', $practitioner);

        $schedule = $practitioner->schedules()->create($request->validated());

        return ApiResponse::created(new ScheduleResource($schedule->refresh()), 'Working hours added.');
    }

    public function update(StoreScheduleRequest $request, PractitionerSchedule $schedule): JsonResponse
    {
        Gate::authorize('manageSchedule', $schedule->practitioner);

        $schedule->update($request->validated());

        return ApiResponse::success(new ScheduleResource($schedule), 'Working hours updated.');
    }

    public function destroy(PractitionerSchedule $schedule): JsonResponse
    {
        Gate::authorize('manageSchedule', $schedule->practitioner);

        $schedule->delete();

        return ApiResponse::success(null, 'Working hours removed. Existing appointments are not affected.');
    }
}
