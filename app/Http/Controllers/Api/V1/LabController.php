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
use App\Services\Lab\LabPatientVerifier;
use App\Services\Lab\LabWorkflow;
use App\Services\Settings;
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

    /**
     * Scan a wristband at the lab: who is this, and is it the right patient for the order?
     */
    public function scan(Request $request, LabPatientVerifier $verifier): JsonResponse
    {
        abort_unless($request->user()->can('lab_orders.collect') || $request->user()->can('lab_orders.record_results'), 403);
        $data = $request->validate([
            'value' => ['required', 'string', 'max:60'],
            'lab_order_id' => ['nullable', 'string', Rule::exists('lab_orders', 'ulid')],
        ]);

        $order = isset($data['lab_order_id']) ? LabOrder::query()->where('ulid', $data['lab_order_id'])->first() : null;
        $result = $verifier->verify($data['value'], $order, $request->user());
        $patient = $result['patient'];

        $message = match ($result['match']) {
            true => "Patient confirmed for {$order->order_no}.",
            false => $patient ? 'WRONG PATIENT. Do not collect or report.' : 'Patient could not be confirmed from this wristband.',
            null => $patient ? 'Patient identified.' : 'Patient could not be identified from this wristband.',
        };

        return ApiResponse::success([
            'match' => $result['match'],
            'tag' => ['code' => $result['tag']->code, 'status' => $result['tag']->status->value],
            'patient' => $patient ? [
                'id' => $patient->ulid,
                'patient_no' => $patient->patient_no,
                'full_name' => $patient->fullName(),
                'gender' => $patient->gender?->value,
                'date_of_birth' => $patient->date_of_birth?->toDateString(),
                'age' => $patient->date_of_birth?->age,
            ] : null,
            'order' => $order ? ['id' => $order->ulid, 'order_no' => $order->order_no, 'status' => $order->status->value] : null,
            'open_orders' => $result['open_orders']->map(fn (LabOrder $open) => [
                'id' => $open->ulid,
                'order_no' => $open->order_no,
                'priority' => $open->priority->value,
                'status' => $open->status->value,
                'tests' => $open->items->map(fn ($item) => ['code' => $item->test->code, 'name' => $item->test->name, 'status' => $item->status->value, 'specimen_type' => $item->test->specimen_type])->values(),
            ])->values(),
            'alerts' => $result['alerts'],
        ], $message);
    }

    public function collect(Request $request, LabOrder $labOrder, LabPatientVerifier $verifier, Settings $settings): JsonResponse
    {
        Gate::authorize('lab_orders.collect');
        $data = $request->validate([
            'items' => ['nullable', 'array'],
            'items.*' => ['string'],
            'scan_value' => [$settings->get('lab.require_wristband_scan_for_collection') ? 'required' : 'nullable', 'string', 'max:60'],
        ], ['scan_value.required' => "Scan the patient's wristband before collecting samples."]);

        if (isset($data['scan_value']) && ! $verifier->verify($data['scan_value'], $labOrder, $request->user())['match']) {
            return ApiResponse::error('The scanned wristband does not belong to this lab order\'s patient. Samples were NOT collected.', 422);
        }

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
