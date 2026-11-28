<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AvailabilityRequest;
use App\Http\Responses\ApiResponse;
use App\Models\Department;
use App\Models\Practitioner;
use App\Services\Availability\AvailabilityService;
use App\Services\Availability\SlotPresenter;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Open slots for staff booking (no patient booking-window limits).
 */
class AvailabilityController extends Controller
{
    public function __invoke(AvailabilityRequest $request, AvailabilityService $availability, SlotPresenter $presenter): JsonResponse
    {
        Gate::authorize('schedules.view');

        $from = CarbonImmutable::parse($request->input('date_from'));
        $to = CarbonImmutable::parse($request->input('date_to', $request->input('date_from')));

        $slots = $request->filled('practitioner')
            ? $availability->forPractitioner(Practitioner::query()->with('department')->where('ulid', $request->input('practitioner'))->firstOrFail(), $from, $to)
            : $availability->forDepartment(Department::query()->where('slug', $request->input('department'))->firstOrFail(), $from, $to);

        return ApiResponse::success($presenter->present($slots, withPractitioners: true));
    }
}
