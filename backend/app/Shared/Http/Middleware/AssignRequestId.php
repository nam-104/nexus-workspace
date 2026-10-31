<?php

namespace App\Shared\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives each request an id, adds it to every log line of the request and returns it in X-Request-ID.
 * An id sent by the caller is kept only when it is short and made of safe characters (no log injection).
 */
class AssignRequestId
{
    public const HEADER = 'X-Request-ID';

    public function handle(Request $request, Closure $next): Response
    {
        $sent = $request->headers->get(self::HEADER);
        $id = is_string($sent) && preg_match('/^[A-Za-z0-9._-]{8,64}$/', $sent) === 1 ? $sent : (string) Str::uuid();

        $request->attributes->set('request_id', $id);
        Log::shareContext(['request_id' => $id]);

        try {
            $response = $next($request);
            $response->headers->set(self::HEADER, $id);

            return $response;
        } finally {
            // Long-lived workers: nothing of this request may stay in the log context. Channels that were already
            // resolved keep their own copy of the shared context, so it is removed from them as well.
            Log::flushSharedContext();
            Log::withoutContext(['request_id', 'tenant_id']);
        }
    }
}
