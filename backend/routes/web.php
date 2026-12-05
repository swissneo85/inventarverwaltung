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
