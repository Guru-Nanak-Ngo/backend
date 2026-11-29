<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\DosingFrequency;
use App\Enums\PrescriptionStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\PrescriptionResource;
use App\Http\Responses\ApiResponse;
use App\Models\Bill;
use App\Models\Consultation;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\Visit;
use App\Services\Pharmacy\PrescriptionWorkflow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Doctor prescriptions and the pharmacy counter (queue, charge, dispense).
 */
class PrescriptionController extends Controller
{
    public const RELATIONS = ['patient', 'visit', 'prescribedBy', 'dispensedBy', 'items.drug', 'items.substitutedDrug'];

    public function __construct(private PrescriptionWorkflow $workflow) {}

    /**
     * Doctor sends the patient to the pharmacy.
     */
    public function store(Request $request, Visit $visit): JsonResponse
    {
        Gate::authorize('prescriptions.create');
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*.drug' => ['nullable', 'string', 'max:30'],
            'items.*.drug_name' => ['required_without:items.*.drug', 'nullable', 'string', 'max:200'],
            'items.*.dose' => ['nullable', 'string', 'max:50'],
            'items.*.dose_units' => ['nullable', 'numeric', 'min:0.25', 'max:100'],
            'items.*.route' => ['nullable', 'string', 'max:30'],
            'items.*.frequency' => ['nullable', 'string', 'max:30'],
            'items.*.duration_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'items.*.quantity' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'items.*.instructions' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'consultation_id' => ['nullable', 'string', Rule::exists('consultations', 'ulid')],
        ], ['items.*.drug_name.required_without' => 'Pick a drug from the catalogue or type its name.']);

        $prescription = $this->workflow->prescribe(
            $visit,
            array_values($data['items']),
            $request->user(),
            $data['notes'] ?? null,
            isset($data['consultation_id']) ? Consultation::query()->where('ulid', $data['consultation_id'])->first() : null,
        );

        return ApiResponse::created(new PrescriptionResource($prescription->load(self::RELATIONS)), "Prescription {$prescription->prescription_no} sent to the pharmacy.");
    }

    /**
     * Pharmacy queue: open prescriptions, oldest first.
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('prescriptions.view');
        $data = $request->validate([
            'status' => ['nullable', Rule::enum(PrescriptionStatus::class)],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'q' => ['nullable', 'string', 'max:60'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $prescriptions = Prescription::query()->with(self::RELATIONS)
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status), fn ($query) => $query->whereIn('status', PrescriptionStatus::open()))
            ->when($data['date'] ?? null, fn ($query, $date) => $query->whereDate('prescribed_at', $date))
            ->when($data['q'] ?? null, fn ($query, string $term) => $query->where(fn ($inner) => $inner
                ->where('prescription_no', strtoupper($term))
                ->orWhereHas('patient', fn ($patient) => $patient->search($term))))
            ->orderBy('prescribed_at')
            ->paginate($data['per_page'] ?? 25);

        return ApiResponse::success(PrescriptionResource::collection($prescriptions));
    }

    public function show(Prescription $prescription): JsonResponse
    {
        Gate::authorize('prescriptions.view');

        return ApiResponse::success(new PrescriptionResource($prescription->load(self::RELATIONS)));
    }

    public function charge(Request $request, Prescription $prescription): JsonResponse
    {
        Gate::authorize('prescriptions.dispense');

        $this->workflow->charge($prescription, $this->planInput($request), $request->user());
        $prescription->load(self::RELATIONS);
        $due = $this->workflow->amountDue($prescription);

        return ApiResponse::success(
            [...(new PrescriptionResource($prescription))->resolve($request), 'bill_id' => Bill::query()->where('visit_id', $prescription->visit_id)->value('ulid')],
            $due > 0 ? "{$this->workflow->money($due)} added to the bill. Collect payment, then dispense." : 'Nothing to pay. Dispense the drugs.',
        );
    }

    public function dispense(Request $request, Prescription $prescription): JsonResponse
    {
        Gate::authorize('prescriptions.dispense');

        $this->workflow->dispense($prescription, $this->planInput($request), $request->user());
        $prescription->load(self::RELATIONS);

        return ApiResponse::success(new PrescriptionResource($prescription), $prescription->status === PrescriptionStatus::Dispensed
            ? 'Drugs dispensed.'
            : 'Dispensed. Some items were not given; the patient has been told where to get them.');
    }

    public function cancel(Request $request, Prescription $prescription): JsonResponse
    {
        Gate::authorize('prescriptions.update');
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $this->workflow->cancel($prescription, $request->user(), $data['reason']);

        return ApiResponse::success(new PrescriptionResource($prescription->load(self::RELATIONS)), 'Prescription cancelled.');
    }

    public function forVisit(Visit $visit): JsonResponse
    {
        Gate::authorize('prescriptions.view');

        return ApiResponse::success(PrescriptionResource::collection(Prescription::query()->with(self::RELATIONS)->where('visit_id', $visit->id)->latest('prescribed_at')->get()));
    }

    public function forPatient(Patient $patient): JsonResponse
    {
        Gate::authorize('prescriptions.view');

        return ApiResponse::success(PrescriptionResource::collection(Prescription::query()->with(self::RELATIONS)->where('patient_id', $patient->id)->latest('prescribed_at')->paginate(25)));
    }

    /**
     * Patient app: own prescriptions.
     */
    public function mine(Request $request): JsonResponse
    {
        Gate::authorize('prescriptions.view_own');

        $patientId = Patient::query()->where('user_id', $request->user()->id)->value('id') ?? 0;

        return ApiResponse::success(PrescriptionResource::collection(Prescription::query()->with(self::RELATIONS)->where('patient_id', $patientId)->latest('prescribed_at')->paginate(25)));
    }

    /**
     * Prefill the prescription form from the medications in the consultation notes.
     */
    public function draftFromConsultation(Consultation $consultation): JsonResponse
    {
        Gate::authorize('prescriptions.create');
        Gate::authorize('view', $consultation);

        $medications = ($consultation->final_notes ?? $consultation->draft_notes ?? [])['medications'] ?? [];

        $items = collect($medications)->map(function (array $medication): array {
            $drug = $this->workflow->matchCatalogue((string) ($medication['name'] ?? ''), $medication['dose'] ?? null)->first();
            $frequency = DosingFrequency::parse($medication['frequency'] ?? null);
            $days = self::days($medication['duration'] ?? null);

            return [
                'from_notes' => $medication,
                'drug' => $drug ? DrugController::present($drug) : null,
                'drug_name' => $drug?->displayName() ?? ($medication['name'] ?? null),
                'dose' => $medication['dose'] ?? null,
                'route' => $medication['route'] ?? null,
                'frequency' => $frequency?->value ?? ($medication['frequency'] ?? null),
                'duration_days' => $days,
                'quantity' => $this->workflow->suggestQuantity($drug, 1, $frequency, $days),
            ];
        })->values();

        return ApiResponse::success(['consultation_id' => $consultation->ulid, 'items' => $items], $items->isEmpty()
            ? 'No medications in the consultation notes.'
            : 'Review each drug, dose and quantity before sending to the pharmacy.');
    }

    /**
     * "5 days" → 5, "1 week" → 7, "2/52" → 14, "1 month" → 30.
     */
    public static function days(?string $duration): ?int
    {
        if ($duration === null || ! preg_match('/(\d+)\s*(\/52|\/7|\/12)?\s*(day|week|wk|month)?/i', $duration, $match)) {
            return null;
        }

        $number = (int) $match[1];
        $unit = strtolower(($match[2] ?? '') ?: ($match[3] ?? 'day'));

        return match (true) {
            in_array($unit, ['/52', 'week', 'wk'], true) => $number * 7,
            in_array($unit, ['/12', 'month'], true) => $number * 30,
            default => $number,
        };
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private function planInput(Request $request): ?array
    {
        $data = $request->validate([
            'items' => ['nullable', 'array'],
            'items.*.id' => ['required', 'string'],
            'items.*.quantity' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'items.*.drug' => ['nullable', 'string', 'max:30'],
            'items.*.note' => ['nullable', 'string', 'max:500'],
        ]);

        return isset($data['items']) ? array_values($data['items']) : null;
    }
}
