<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Trennt den MCP-Host (MCP_URL) von der Webseite.
 *
 * Auf dem MCP-Host gibt es nur /mcp, /oauth/* und /.well-known/*, alles andere
 * (auch /api) liefert 404. Ausserdem werden alle Adressen, die Laravel dort erzeugt
 * (OAuth-Metadaten, Weiterleitungen), mit MCP_URL gebildet. Die Metadaten müssen
 * genau MCP_URL/mcp als «resource» enthalten.
 *
 * Die Routen selbst sind zusätzlich per Route::domain() an den MCP-Host gebunden,
 * auf dem App-Host gibt es sie also nicht.
 */
class McpHost
{
    public const ERLAUBTE_PFADE = ['mcp', 'oauth', 'oauth/*', '.well-known/*'];

    public function handle(Request $request, Closure $next): Response
    {
        $mcpUrl = rtrim((string) config('mcp.url'), '/');

        if ($mcpUrl === '' || strcasecmp($request->getHost(), (string) parse_url($mcpUrl, PHP_URL_HOST)) !== 0) {
            return $next($request);
        }

        URL::forceRootUrl($mcpUrl);
        URL::forceScheme((string) parse_url($mcpUrl, PHP_URL_SCHEME));

        if (! $request->is(...self::ERLAUBTE_PFADE)) {
            abort(404);
        }

        $response = $next($request);

        // Login- und Freigabeseite dürfen nicht in fremde Seiten eingebettet werden.
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'", false);

        return $response;
    }
}
