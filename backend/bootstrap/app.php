<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Actions\ActionException;
use App\Http\Middleware\CheckRole;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: 'routes/web.php',
        api: 'routes/api.php',
        commands: 'routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'role' => CheckRole::class,
        ]);
        
        $middleware->api();
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Fachliche Fehler aus Actions sind keine Störungen, nicht ins Log schreiben.
        $exceptions->dontReport(ActionException::class);
    })->create();
