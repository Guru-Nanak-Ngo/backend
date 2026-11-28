<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\LabOrderStatus;
use App\Enums\LabPriority;
use App\Http\Controllers\Controller;
use App\Http\Resources\LabOrderResource;
use App\Http\Responses\ApiResponse;
use App\Models\Consultation;
use App\Models\LabOrder;
use App\Models\LabOrderItem;
use App\Models\LabTest;
use App\Models\Patient;
use App\Models\Visit;
use App\Services\Lab\LabWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Lab: test catalogue, doctor orders, sample collection, results.
 */
class LabController extends Controller
{
    public const RELATIONS = ['patient', 'visit', 'orderedBy', 'collectedBy', 'items.test', 'items.results.parameter', 'items.resultedBy'];

    public function __construct(private LabWorkflow $lab) {}

    public function tests(): JsonResponse
    {
        Gate::authorize('lab_orders.view');

        $tests = LabTest::query()->with('parameters')->where('is_active', true)->orderBy('section')->orderBy('name')->get()
            ->map(fn (LabTest $test) => [
                'code' => $test->code,
                'name' => $test->name,
                'section' => $test->section,
                'specimen_type' => $test->specimen_type,
                'turnaround_minutes' => $test->turnaround_minutes,
                'instructions' => $test->instructions,
                'parameters' => $test->parameters->map(fn ($parameter) => [
                    'code' => $parameter->code,
                    'name' => $parameter->name,
                    'value_type' => $parameter->value_type,
                    'unit' => $parameter->unit,
                    'reference_range' => $parameter->referenceRange(),
                    'choices' => $parameter->choices,
                ])->values(),
            ]);

        return ApiResponse::success($tests);
    }

    /**
     * Doctor sends the patient to the lab.
     */
    public function store(Request $request, Visit $visit): JsonResponse
    {
        Gate::authorize('lab_orders.create');
        $data = $request->validate([
            'tests' => ['required', 'array', 'min:1', 'max:20'],
            'tests.*' => ['string', 'distinct'],
            'priority' => ['nullable', Rule::enum(LabPriority::class)],
            'clinical_notes' => ['nullable', 'string', 'max:2000'],
            'consultation_id' => ['nullable', 'string', Rule::exists('consultations', 'ulid')],
        ]);

        $order = $this->lab->place(
            $visit,
            array_values($data['tests']),
            LabPriority::tryFrom((string) ($data['priority'] ?? '')) ?? LabPriority::Routine,
            $request->user(),
            $data['clinical_notes'] ?? null,
            isset($data['consultation_id']) ? Consultation::query()->where('ulid', $data['consultation_id'])->first() : null,
        );

        return ApiResponse::created(new LabOrderResource($order->load(self::RELATIONS)), "Lab order {$order->order_no} sent to the lab.");
    }

    /**
     * Lab worklist: open orders, STAT first, then oldest.
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('lab_orders.view');
        $data = $request->validate([
            'status' => ['nullable', Rule::enum(LabOrderStatus::class)],
            'priority' => ['nullable', Rule::enum(LabPriority::class)],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'q' => ['nullable', 'string', 'max:60'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $orders = LabOrder::query()
            ->with(self::RELATIONS)
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status),
                fn ($query) => $query->whereIn('status', [LabOrderStatus::Ordered, LabOrderStatus::SampleCollected, LabOrderStatus::InProgress]))
            ->when($data['priority'] ?? null, fn ($query, $priority) => $query->where('priority', $priority))
            ->when($data['date'] ?? null, fn ($query, $date) => $query->whereDate('ordered_at', $date))
            ->when($data['q'] ?? null, fn ($query, $term) => $query->where(fn ($inner) => $inner
                ->where('order_no', strtoupper($term))
                ->orWhereHas('items', fn ($items) => $items->where('specimen_label', strtoupper($term)))
                ->orWhereHas('patient', fn ($patient) => $patient->search($term))))
            ->orderByRaw("case priority when 'stat' then 0 when 'urgent' then 1 else 2 end")
            ->orderBy('ordered_at')
            ->paginate($data['per_page'] ?? 25);

        return ApiResponse::success(LabOrderResource::collection($orders));
    }

    public function show(LabOrder $labOrder): JsonResponse
    {
        Gate::authorize('lab_orders.view');

        return ApiResponse::success(new LabOrderResource($labOrder->load(self::RELATIONS)));
    }

    public function collect(Request $request, LabOrder $labOrder): JsonResponse
    {
        Gate::authorize('lab_orders.collect');
        $data = $request->validate(['items' => ['nullable', 'array'], 'items.*' => ['string']]);

        $this->lab->collect($labOrder, $request->user(), $data['items'] ?? null);

        return ApiResponse::success(new LabOrderResource($labOrder->refresh()->load(self::RELATIONS)), 'Samples collected. Label the specimens.');
    }

    public function results(Request $request, LabOrderItem $labOrderItem): JsonResponse
    {
        Gate::authorize('lab_orders.record_results');
        $data = $request->validate([
            'results' => ['required', 'array'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $item = $this->lab->recordResults($labOrderItem, $data['results'], $request->user(), $data['notes'] ?? null);
        $order = $item->order->refresh()->load(self::RELATIONS);

        $message = match (true) {
            $item->has_critical => 'Results recorded. CRITICAL values: inform the doctor immediately.',
            $item->has_abnormal => 'Results recorded. Some values are outside the reference range.',
            default => 'Results recorded.',
        };

        return ApiResponse::success(new LabOrderResource($order), $message);
    }

    public function cancel(Request $request, LabOrder $labOrder): JsonResponse
    {
        Gate::authorize('lab_orders.update');
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $this->lab->cancel($labOrder, $request->user(), $data['reason']);

        return ApiResponse::success(new LabOrderResource($labOrder->refresh()->load(self::RELATIONS)), 'Lab order cancelled.');
    }

    public function forVisit(Visit $visit): JsonResponse
    {
        Gate::authorize('lab_orders.view');

        return ApiResponse::success(LabOrderResource::collection(LabOrder::query()->with(self::RELATIONS)->where('visit_id', $visit->id)->latest('ordered_at')->get()));
    }

    public function forPatient(Patient $patient): JsonResponse
    {
        Gate::authorize('lab_orders.view');

        return ApiResponse::success(LabOrderResource::collection(LabOrder::query()->with(self::RELATIONS)->where('patient_id', $patient->id)->latest('ordered_at')->paginate(25)));
    }

    /**
     * Patient app: own completed results.
     */
    public function mine(Request $request): JsonResponse
    {
        Gate::authorize('lab_orders.view_own');

        $patientId = Patient::query()->where('user_id', $request->user()->id)->value('id') ?? 0;

        return ApiResponse::success(LabOrderResource::collection(LabOrder::query()->with(self::RELATIONS)
            ->where('patient_id', $patientId)->where('status', LabOrderStatus::Completed)->latest('completed_at')->paginate(25)));
    }
}
