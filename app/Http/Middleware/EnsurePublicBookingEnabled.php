<?php

namespace App\Http\Middleware;

use App\Http\Responses\ApiResponse;
use App\Services\Settings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Closes the public booking API when the admin switches online booking off.
 */
class EnsurePublicBookingEnabled
{
    public function __construct(private Settings $settings) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->settings->get('appointments.public_booking_enabled')) {
            $phone = $this->settings->get('hospital.phone');

            return ApiResponse::error(
                'Online booking is currently unavailable.'.($phone ? " Please call {$phone}." : ' Please contact the hospital.'),
                503,
            );
        }

        return $next($request);
    }
}
