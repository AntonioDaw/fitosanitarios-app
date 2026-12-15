<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CuentaActiva
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user('api')?->activo) {
            return response()->json(['message' => 'La cuenta está inactiva.'], 403);
        }

        return $next($request);
    }
}
