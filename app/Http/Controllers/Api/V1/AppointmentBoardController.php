<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Appointments\ExpireUnpaidAppointments;
use App\Enums\AppointmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\AppointmentResource;
use App\Http\Responses\ApiResponse;
use App\Models\Appointment;
use App\Models\Practitioner;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Reception / clinic dashboards.
 */
class AppointmentBoardController extends Controller
{
    /**
     * The day per practitioner, with the live waiting queue.
     */
    public function board(Request $request, ExpireUnpaidAppointments $expireUnpaid): JsonResponse
    {
        Gate::authorize('viewAny', Appointment::class);
        $data = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'department' => ['nullable', 'string'],
        ]);
        $expireUnpaid->handle();

        $date = CarbonImmutable::parse($data['date'] ?? now()->toDateString());

        $appointments = Appointment::query()
            ->with(AppointmentController::RELATIONS)
            ->whereDate('start_at', $date->toDateString())
            ->whereNotIn('status', [AppointmentStatus::Expired, AppointmentStatus::Rejected])
            ->when(isset($data['department']), fn ($query) => $query->whereRelation('department', 'slug', $data['department']))
            ->orderBy('start_at')
            ->get();

        $columns = $appointments->groupBy('practitioner_id')->map(function (Collection $items) use ($request): array {
            /** @var Practitioner $practitioner */
            $practitioner = $items->first()->practitioner;

            return [
                'practitioner' => ['id' => $practitioner->ulid, 'name' => $practitioner->displayName()],
                'counts' => $this->counts($items),
                'now_serving' => $this->summary($items->firstWhere('status', AppointmentStatus::InProgress), $request),
                'queue' => $items->where('status', AppointmentStatus::CheckedIn)->sortBy('queue_number')
                    ->map(fn (Appointment $appointment) => $this->summary($appointment, $request))->values(),
                'appointments' => AppointmentResource::collection($items->values())->resolve($request),
            ];
        })->values();

        return ApiResponse::success([
            'date' => $date->toDateString(),
            'totals' => $this->counts($appointments),
            'practitioners' => $columns,
        ]);
    }

    /**
     * Status counts for a date range (default: today).
     */
    public function stats(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Appointment::class);
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        $from = CarbonImmutable::parse($data['from'] ?? now()->toDateString())->startOfDay();
        $to = CarbonImmutable::parse($data['to'] ?? $from->toDateString())->endOfDay();

        $appointments = Appointment::query()->whereBetween('start_at', [$from, $to])->get(['id', 'status', 'channel']);

        return ApiResponse::success([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'total' => $appointments->count(),
            'by_status' => $this->counts($appointments),
            'by_channel' => $appointments->countBy(fn (Appointment $appointment) => $appointment->channel->value),
            'awaiting_approval' => Appointment::query()->where('status', AppointmentStatus::Pending)->where('start_at', '>=', now())->count(),
        ]);
    }

    /**
     * @param  Collection<int, Appointment>  $appointments
     * @return array<string, int>
     */
    private function counts(Collection $appointments): array
    {
        $counts = array_fill_keys(AppointmentStatus::values(), 0);

        foreach ($appointments as $appointment) {
            $counts[$appointment->status->value]++;
        }

        return $counts;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function summary(?Appointment $appointment, Request $request): ?array
    {
        return $appointment ? [
            'id' => $appointment->ulid,
            'reference' => $appointment->reference,
            'queue_number' => $appointment->queue_number,
            'patient' => $appointment->patient->fullName(),
            'start_at' => $appointment->start_at->toIso8601String(),
            'checked_in_at' => $appointment->checked_in_at?->toIso8601String(),
        ] : null;
    }
}
