<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Die Vue-App (index.html) liefert Nginx direkt aus, nicht Laravel.
| Laravel bekommt nur /api und *.php. Es gibt deshalb absichtlich keine
| Rückfallroute: Unbekannte Pfade beantwortet Laravel mit 404.
|
*/

// API Health Check
Route::get('/health', function () {
    return response()->json(['status' => 'ok', 'timestamp' => now()]);
});

// Upload-Link vom Handy (MCP-Werkzeug upload-link-erstellen), ohne Anmeldung, nur mit Token.
// Auf dem MCP-Host gibt es /u nicht (McpHost).
Route::middleware('throttle:upload-link')
    ->where(['token' => '[A-Za-z0-9_-]{43}'])
    ->group(function () {
        Route::get('/u/{token}', [\App\Http\Controllers\Web\UploadLinkController::class, 'show']);
        Route::post('/u/{token}', [\App\Http\Controllers\Web\UploadLinkController::class, 'store']);
    });
