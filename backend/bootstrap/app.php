<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;
use App\Actions\ActionException;
use App\Http\Middleware\CheckRole;
use App\Http\Middleware\McpHost;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: 'routes/web.php',
        api: 'routes/api.php',
        commands: 'routes/console.php',
        health: '/up',
        then: function () {
            // MCP-Server und OAuth nur, wenn MCP_URL gesetzt ist (eigener Host, siehe routes/mcp.php)
            if (config('mcp.url')) {
                Route::group([], base_path('routes/mcp.php'));
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'role' => CheckRole::class,
        ]);

        // Vor allem anderen: auf dem MCP-Host nur MCP/OAuth zulassen
        $middleware->prepend(McpHost::class);

        // Die App läuft hinter Nginx Proxy Manager (und Nginx im Container).
        // Nötig für https in erzeugten Adressen und die echte Client-IP im Login-Protokoll.
        // Vertraut wird nur dem NPM (192.168.10.5); PHP sieht ihn als REMOTE_ADDR.
        $middleware->trustProxies(at: ['192.168.10.5']);

        // Nicht angemeldet auf der Freigabeseite → Login-Seite des MCP-Hosts
        $middleware->redirectGuestsTo(fn () => Route::has('mcp.login') ? route('mcp.login') : null);

        $middleware->api();
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Fachliche Fehler aus Actions sind keine Störungen, nicht ins Log schreiben.
        $exceptions->dontReport(ActionException::class);

        // /mcp antwortet immer als JSON: ohne Token 401 (mit WWW-Authenticate) statt
        // Weiterleitung zur Login-Seite, auch wenn der Client kein Accept: application/json schickt.
        $exceptions->shouldRenderJsonWhen(fn ($request) => $request->is('mcp') || $request->expectsJson());
    })->create();
