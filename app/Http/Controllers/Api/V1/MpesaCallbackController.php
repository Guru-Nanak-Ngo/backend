<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Payments\AppointmentPayments;
use App\Services\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Safaricom Daraja STK push result callback.
 * The URL carries a secret token (rotatable in settings); unknown tokens get a 404.
 */
class MpesaCallbackController extends Controller
{
    public function __invoke(Request $request, string $token, Settings $settings, AppointmentPayments $payments): JsonResponse
    {
        abort_unless(hash_equals($settings->mpesaCallbackToken(), $token), 404);

        $payment = $payments->handleCallback($request->json()->all());

        Log::info('M-Pesa STK callback received', [
            'checkout_request_id' => $request->input('Body.stkCallback.CheckoutRequestID'),
            'result_code' => $request->input('Body.stkCallback.ResultCode'),
            'matched' => $payment !== null,
        ]);

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }
}
