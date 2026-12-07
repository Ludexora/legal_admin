<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyServiceToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('services.internal_api.token');
        $incoming = (string) ($request->bearerToken() ?? '');

        if ($expected === '') {
            return response()->json(['error' => 'Internal API authentication is not configured.'], 503);
        }
        if ($incoming === '' || ! hash_equals($expected, $incoming)) {
            return response()->json(['error' => 'Unauthorized.'], 401);
        }

        return $next($request);
    }
}
