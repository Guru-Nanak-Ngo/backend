<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\VisitType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreAppointmentFeeRequest;
use App\Http\Resources\AppointmentFeeResource;
use App\Http\Responses\ApiResponse;
use App\Models\AppointmentFee;
use App\Models\Department;
use App\Services\FeeResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Appointment pricing rules (admin) and price quotes (staff).
 */
class AppointmentFeeController extends Controller
{
    public function index(): JsonResponse
    {
        Gate::authorize('billing.view');

        $fees = AppointmentFee::query()->with(['department', 'practitioner.user'])->get()
            ->sortByDesc(fn (AppointmentFee $fee) => [$fee->is_active, $fee->specificity()])
            ->values();

        return ApiResponse::success(AppointmentFeeResource::collection($fees));
    }

    public function store(StoreAppointmentFeeRequest $request): JsonResponse
    {
        Gate::authorize('settings.manage_payments');

        $fee = AppointmentFee::query()->create($request->ruleAttributes());

        return ApiResponse::created(new AppointmentFeeResource($fee->load(['department', 'practitioner.user'])), 'Price rule created.');
    }

    public function update(StoreAppointmentFeeRequest $request, AppointmentFee $appointmentFee): JsonResponse
    {
        Gate::authorize('settings.manage_payments');

        $appointmentFee->update($request->ruleAttributes());

        return ApiResponse::success(new AppointmentFeeResource($appointmentFee->load(['department', 'practitioner.user'])), 'Price rule updated. Existing appointments keep their original price.');
    }

    public function destroy(AppointmentFee $appointmentFee): JsonResponse
    {
        Gate::authorize('settings.manage_payments');

        $appointmentFee->delete();

        return ApiResponse::success(null, 'Price rule deleted.');
    }

    /**
     * What a booking would cost right now.
     */
    public function quote(Request $request, FeeResolver $fees): JsonResponse
    {
        abort_unless($request->user()->can('appointments.create') || $request->user()->can('billing.view'), 403);

        return ApiResponse::success(self::quoteFrom($request, $fees));
    }

    /**
     * Shared with the public quote endpoint.
     *
     * @return array<string, mixed>
     */
    public static function quoteFrom(Request $request, FeeResolver $fees): array
    {
        $data = $request->validate([
            'department' => ['required', 'string', Rule::exists('departments', 'slug')],
            'practitioner' => ['nullable', 'string', Rule::exists('practitioners', 'ulid')],
            'visit_type' => ['nullable', Rule::enum(VisitType::class)],
        ]);

        $department = Department::query()->where('slug', $data['department'])->firstOrFail();
        $practitioner = isset($data['practitioner'])
            ? $department->practitioners()->where('ulid', $data['practitioner'])->firstOrFail()
            : null;

        $quote = $fees->quote($department, $practitioner, VisitType::tryFrom($data['visit_type'] ?? '') ?? VisitType::New);
        unset($quote['rule_id']);

        return $quote;
    }
}
