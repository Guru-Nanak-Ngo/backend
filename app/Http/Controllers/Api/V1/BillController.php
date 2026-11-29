<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\BillStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\BillResource;
use App\Http\Resources\PaymentResource;
use App\Http\Responses\ApiResponse;
use App\Models\Bill;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Visit;
use App\Rules\KenyanPhone;
use App\Services\Payments\BillPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Visit bills and their payments.
 */
class BillController extends Controller
{
    public const RELATIONS = ['patient', 'visit', 'items', 'payments'];

    public function __construct(private BillPayments $payments) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('billing.view');
        $data = $request->validate([
            'status' => ['nullable', Rule::enum(BillStatus::class)],
            'q' => ['nullable', 'string', 'max:60'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $bills = Bill::query()->with(self::RELATIONS)
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($data['q'] ?? null, fn ($query, string $term) => $query->where(fn ($inner) => $inner
                ->where('bill_no', strtoupper($term))
                ->orWhereHas('patient', fn ($patient) => $patient->search($term))))
            ->latest('id')
            ->paginate($data['per_page'] ?? 25);

        return ApiResponse::success(BillResource::collection($bills));
    }

    public function show(Bill $bill): JsonResponse
    {
        Gate::authorize('billing.view');

        return ApiResponse::success(new BillResource($bill->load(self::RELATIONS)));
    }

    public function forVisit(Visit $visit): JsonResponse
    {
        Gate::authorize('billing.view');

        $bill = Bill::query()->where('visit_id', $visit->id)->first();

        return $bill
            ? ApiResponse::success(new BillResource($bill->load(self::RELATIONS)))
            : ApiResponse::error('This visit has no charges yet.', 404);
    }

    public function mpesa(Request $request, Bill $bill): JsonResponse
    {
        Gate::authorize('payments.collect');
        $data = $request->validate(['phone' => ['nullable', 'string', new KenyanPhone]]);

        $payment = $this->payments->requestMpesa($bill, $data['phone'] ?? null, $request->user());

        return $this->respond($bill, $payment, 'M-Pesa prompt sent to the patient\'s phone.');
    }

    public function cash(Request $request, Bill $bill): JsonResponse
    {
        Gate::authorize('payments.collect');
        $data = $request->validate(['reference' => ['nullable', 'string', 'max:100']]);

        $payment = $this->payments->recordCash($bill, $request->user(), $data['reference'] ?? null);

        return $this->respond($bill, $payment, 'Cash payment recorded.');
    }

    public function waive(Request $request, Bill $bill): JsonResponse
    {
        Gate::authorize('payments.waive');
        $data = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $payment = $this->payments->waive($bill, $request->user(), $data['reason']);

        return $this->respond($bill, $payment, 'Bill waived.');
    }

    /**
     * Patient app: own bills.
     */
    public function mine(Request $request): JsonResponse
    {
        Gate::authorize('billing.view_own');

        $patientId = Patient::query()->where('user_id', $request->user()->id)->value('id') ?? 0;

        return ApiResponse::success(BillResource::collection(Bill::query()->with(['items', 'payments'])->where('patient_id', $patientId)->latest('id')->paginate(25)));
    }

    private function respond(Bill $bill, Payment $payment, string $message): JsonResponse
    {
        return ApiResponse::success([
            'payment' => (new PaymentResource($payment->load('initiator')))->resolve(),
            'bill' => (new BillResource($bill->refresh()->load(self::RELATIONS)))->resolve(),
        ], $message);
    }
}
