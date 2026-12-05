<?php

use App\Http\Controllers\Mcp\LoginController;
use App\Http\Middleware\EnsureUserIsActive;
use App\Mcp\Servers\InventarServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

/*
|--------------------------------------------------------------------------
| MCP-Server und OAuth (Passport)
|--------------------------------------------------------------------------
|
| Wird nur geladen, wenn MCP_URL gesetzt ist (bootstrap/app.php), und gilt
| nur auf dem MCP-Host. Auf dem App-Host gibt es diese Pfade nicht.
|
|   /mcp                           MCP-Endpunkt (Bearer-Token von Passport)
|   /oauth/login                   Login-Seite (Session)
|   /oauth/authorize               Freigabeseite (Passport)
|   /oauth/token                   Token-Endpunkt (Passport)
|   /oauth/register                Client-Registrierung (DCR, laravel/mcp)
|   /.well-known/oauth-*           Metadaten (RFC 9728, RFC 8414)
|
*/

Route::domain((string) parse_url((string) config('mcp.url'), PHP_URL_HOST))->group(function () {

    Route::middleware('web')->group(function () {
        Route::get('/oauth/login', [LoginController::class, 'show'])->name('mcp.login');
        Route::post('/oauth/login', [LoginController::class, 'login'])->middleware('throttle:20,1');
        Route::post('/oauth/logout', [LoginController::class, 'logout'])->name('mcp.logout');
    });

    // Die Routen von Passport, wie sie Passport selbst registrieren würde, nur an den Host gebunden.
    Route::group([
        'as' => 'passport.',
        'prefix' => 'oauth',
        'namespace' => 'Laravel\Passport\Http\Controllers',
    ], base_path('vendor/laravel/passport/routes/web.php'));

    Mcp::oauthRoutes();

    Mcp::web('/mcp', InventarServer::class)
        ->middleware(['auth:api', EnsureUserIsActive::class, 'throttle:mcp']);
});
