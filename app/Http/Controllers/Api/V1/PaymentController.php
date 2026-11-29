<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PaymentMethod;
use App\Enums\TransactionStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Http\Responses\ApiResponse;
use App\Models\Appointment;
use App\Models\Payment;
use App\Services\Payments\AppointmentPayments;
use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * The payments ledger.
 */
class PaymentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('payments.view');

        $data = $request->validate([
            'status' => ['nullable', Rule::enum(TransactionStatus::class)],
            'method' => ['nullable', Rule::enum(PaymentMethod::class)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'q' => ['nullable', 'string', 'max:50'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $payments = Payment::query()
            ->with(['appointment', 'bill', 'patient', 'initiator'])
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($data['method'] ?? null, fn ($query, $method) => $query->where('method', $method))
            ->when($data['from'] ?? null, fn ($query, $from) => $query->where('created_at', '>=', CarbonImmutable::parse($from)->startOfDay()))
            ->when($data['to'] ?? null, fn ($query, $to) => $query->where('created_at', '<=', CarbonImmutable::parse($to)->endOfDay()))
            ->when($data['q'] ?? null, function ($query, string $term): void {
                $query->where(fn ($inner) => $inner
                    ->where('mpesa_receipt', strtoupper($term))
                    ->orWhere('phone', PhoneNumber::normalize($term) ?? $term)
                    ->orWhereRelation('appointment', 'reference', Appointment::normalizeReference($term)));
            })
            ->latest('id')
            ->paginate($data['per_page'] ?? 25);

        return ApiResponse::success(PaymentResource::collection($payments), meta: [
            'totals' => [
                'collected' => (float) Payment::query()->where('status', TransactionStatus::Success)->whereIn('method', [PaymentMethod::Mpesa, PaymentMethod::Cash])
                    ->when($data['from'] ?? null, fn ($query, $from) => $query->where('created_at', '>=', CarbonImmutable::parse($from)->startOfDay()))
                    ->when($data['to'] ?? null, fn ($query, $to) => $query->where('created_at', '<=', CarbonImmutable::parse($to)->endOfDay()))
                    ->sum('amount'),
            ],
        ]);
    }

    public function show(Payment $payment): JsonResponse
    {
        Gate::authorize('payments.view');

        return ApiResponse::success(new PaymentResource($payment->load(['appointment', 'bill', 'patient', 'initiator'])));
    }

    /**
     * Ask Safaricom for the result of a pending STK push (if the callback never arrived).
     */
    public function query(Payment $payment, AppointmentPayments $payments): JsonResponse
    {
        Gate::authorize('payments.collect');

        $payment = $payments->query($payment);

        return ApiResponse::success(
            new PaymentResource($payment->load(['appointment', 'bill', 'patient', 'initiator'])),
            $payment->status->isFinal() ? 'Payment status updated.' : 'M-Pesa has not completed this payment yet.',
        );
    }
}
