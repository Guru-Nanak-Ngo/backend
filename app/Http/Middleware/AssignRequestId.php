<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class AssignRequestId
{
    /**
     * Attach a correlation id to the request, log context and response.
     *
     * Clients may send their own `X-Request-Id` (e.g. the mobile app) so a
     * request can be traced end-to-end; otherwise a ULID is generated.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $incoming = (string) $request->header('X-Request-Id');
        $requestId = preg_match('/^[A-Za-z0-9\-_]{8,64}$/', $incoming) ? $incoming : (string) Str::ulid();

        $request->headers->set('X-Request-Id', $requestId);
        Context::add('request_id', $requestId);

        $response = $next($request);
        $response->headers->set('X-Request-Id', $requestId);

        return $response;
    }
}
