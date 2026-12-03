<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the /api/v1 integration API: the Ticketing app sends FIBERMAP_API_TOKEN as a Bearer token.
 * With no token configured the API is closed.
 */
class EnsureIntegrationToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('services.fibermap_api.token');
        $given = (string) $request->bearerToken();

        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['message' => 'Token tidak ada atau tidak valid.'], 401);
        }

        return $next($request);
    }
}
