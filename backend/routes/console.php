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

// MCP-Protokoll: Einträge nach 180 Tagen löschen (App\Models\McpLog::AUFBEWAHRUNG_TAGE)
Artisan::command('mcp-logs:prune', function () {
    $anzahl = \App\Models\McpLog::where('created_at', '<', now()->subDays(\App\Models\McpLog::AUFBEWAHRUNG_TAGE))->delete();
    $this->info("{$anzahl} alte MCP-Protokolleinträge gelöscht.");
})->purpose('Alte Einträge im MCP-Protokoll löschen');

Schedule::command('mcp-logs:prune')->daily()->at('04:45');

// Etikettendruck: erledigte und fehlgeschlagene Aufträge (mit ihren PNGs) nach 30 Tagen löschen
Artisan::command('druckauftraege:prune', function () {
    $anzahl = \App\Models\PrintJob::whereIn('status', [\App\Models\PrintJob::DONE, \App\Models\PrintJob::FAILED])
        ->where('updated_at', '<', now()->subDays(config('etiketten.aufbewahrung_tage')))
        ->delete();
    $this->info("{$anzahl} alte Druckaufträge gelöscht.");
    // Kopplungsanfragen, die nie zugelassen wurden, nach 7 Tagen weg (die exe fragt dann neu an)
    $anfragen = \App\Models\PrintAgent::wartend()->where('updated_at', '<', now()->subDays(7))->delete();
    $this->info("{$anfragen} alte Kopplungsanfragen gelöscht.");
})->purpose('Alte Druckaufträge löschen');

Schedule::command('druckauftraege:prune')->daily()->at('04:50');
