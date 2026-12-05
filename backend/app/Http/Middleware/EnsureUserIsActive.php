<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Deaktivierte Benutzer kommen nicht mehr an den MCP-Server, auch wenn ihr Token noch gilt.
 */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && ! $request->user()->active) {
            return response()->json(['error' => 'Benutzer ist deaktiviert'], 403);
        }

        return $next($request);
    }
}
