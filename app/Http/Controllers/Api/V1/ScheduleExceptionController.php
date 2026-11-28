<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreScheduleExceptionRequest;
use App\Http\Resources\ScheduleExceptionResource;
use App\Http\Responses\ApiResponse;
use App\Models\Practitioner;
use App\Models\ScheduleException;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ScheduleExceptionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('schedules.view');

        $request->validate([
            'practitioner' => ['nullable', 'string'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $exceptions = ScheduleException::query()
            ->with('practitioner.user')
            ->when($request->filled('practitioner'), fn ($query) => $query->where(fn ($inner) => $inner
                ->whereNull('practitioner_id')
                ->orWhereRelation('practitioner', 'ulid', $request->string('practitioner')->toString())))
            ->where('date', '>=', $request->input('from', now()->toDateString()))
            ->when($request->filled('to'), fn ($query) => $query->where('date', '<=', $request->input('to')))
            ->orderBy('date')
            ->get();

        return ApiResponse::success(ScheduleExceptionResource::collection($exceptions));
    }

    /**
     * Add leave / blocked time / extra hours, optionally over a date range (date → date_to).
     * Omitting practitioner_id creates a hospital-wide closure (schedules.manage only).
     */
    public function store(StoreScheduleExceptionRequest $request): JsonResponse
    {
        $practitioner = $request->filled('practitioner_id')
            ? Practitioner::query()->where('ulid', $request->input('practitioner_id'))->firstOrFail()
            : null;

        $practitioner ? Gate::authorize('manageSchedule', $practitioner) : Gate::authorize('schedules.manage');

        $start = CarbonImmutable::parse($request->input('date'));
        $end = CarbonImmutable::parse($request->input('date_to', $request->input('date')));

        $created = DB::transaction(function () use ($request, $practitioner, $start, $end) {
            $rows = collect();

            for ($date = $start; $date->lte($end); $date = $date->addDay()) {
                $rows->push(ScheduleException::query()->create([
                    'practitioner_id' => $practitioner?->id,
                    'date' => $date->toDateString(),
                    'start_time' => $request->input('start_time'),
                    'end_time' => $request->input('end_time'),
                    'type' => $request->input('type'),
                    'reason' => $request->input('reason'),
                    'created_by' => $request->user()->id,
                ]));
            }

            return $rows;
        });

        return ApiResponse::created(
            ScheduleExceptionResource::collection($created->each->load('practitioner.user')),
            $created->count() === 1 ? 'Schedule exception added.' : "{$created->count()} schedule exceptions added.",
        );
    }

    public function destroy(ScheduleException $scheduleException): JsonResponse
    {
        $scheduleException->practitioner
            ? Gate::authorize('manageSchedule', $scheduleException->practitioner)
            : Gate::authorize('schedules.manage');

        $scheduleException->delete();

        return ApiResponse::success(null, 'Schedule exception removed.');
    }
}
