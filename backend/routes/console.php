<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Tägliches Cleanup
Schedule::command('cache:clear')->daily()->at('03:00');
Schedule::command('auth:clear-resets')->daily()->at('04:00');

// Abgelaufene Upload-Links (MCP upload-link-erstellen) entfernen
Artisan::command('upload-links:prune', function () {
    $anzahl = \App\Models\UploadLink::where('expires_at', '<', now()->subDay())->delete();
    $this->info("{$anzahl} abgelaufene Upload-Links gelöscht.");
})->purpose('Abgelaufene Upload-Links löschen');

// Läuft über schedule:work in supervisord (docker/supervisor.conf)
Schedule::command('upload-links:prune')->hourly();
Schedule::command('passport:purge')->daily()->at('04:30');
