<?php

namespace App\Http\Controllers\Api;

use App\Actions\Druck\AgentAuftraege;
use App\Models\PrintAgent;
use App\Models\PrintJob;
use App\Models\PrintJobItem;
use Illuminate\Http\Request;

/**
 * API für den Druck-Agent auf dem Windows-PC (print-agent/). Geschützt durch
 * App\Http\Middleware\PrintAgentAuth (Token + LAN). Der Agent fragt alle paar
 * Sekunden nach (Polling), es gibt keine Verbindungen vom Server zum PC.
 */
class PrintAgentController extends BaseApiController
{
    public function __construct(private AgentAuftraege $auftraege) {}

    /** Lebenszeichen mit eingelegtem Band, Druckerstatus und Agent-Version. */
    public function heartbeat(Request $request)
    {
        $this->agent($request);

        return $this->success([
            'offen' => PrintJob::where('status', PrintJob::PENDING)->count(),
            'server_zeit' => now()->toIso8601String(),
        ]);
    }

    /**
     * Ältesten wartenden Auftrag holen (bei gemeldeter Bandbreite nur passende).
     * 204 = nichts zu tun.
     */
    public function claim(Request $request)
    {
        $agent = $this->agent($request);
        $band = $request->validate(['bandbreite' => 'nullable|integer|min:3|max:36'])['bandbreite'] ?? null;

        $auftrag = $this->auftraege->abholen($agent, $band);
        if (! $auftrag) {
            return response()->noContent();
        }

        return $this->success(['auftrag' => [
            'id' => $auftrag->id,
            'bandbreite' => $auftrag->bandbreite,
            'vorlage' => $auftrag->vorlage,
            'schnitt' => $auftrag->schnitt,
            'versuch' => $auftrag->versuche,
            'etiketten' => $auftrag->items->map(fn (PrintJobItem $e) => [
                'position' => $e->position,
                'kennung' => $e->kennung,
                'breite_px' => $e->breite_px,
                'hoehe_px' => $e->hoehe_px,
                'png_base64' => $e->png_base64,
            ])->all(),
        ]]);
    }

    /** Ergebnis: done | failed | zurueck, mit Meldung. */
    public function result(Request $request, int $id)
    {
        $this->agent($request);
        $p = $request->validate([
            'status' => 'required|in:done,failed,zurueck',
            'meldung' => 'nullable|string|max:2000',
        ]);

        $auftrag = $this->auftraege->melden(PrintJob::findOrFail($id), $p['status'], $p['meldung'] ?? null);

        return $this->success(['id' => $auftrag->id, 'status' => $auftrag->status]);
    }

    /** Agent anhand des Namens anlegen/aktualisieren; jeder Aufruf zählt als Lebenszeichen. */
    private function agent(Request $request): PrintAgent
    {
        $p = $request->validate([
            'name' => 'required|string|max:100',
            'bandbreite' => 'nullable|integer|min:3|max:36',
            'druckerstatus' => 'nullable|string|max:255',
            'version' => 'nullable|string|max:32',
        ]);

        $agent = PrintAgent::firstOrNew(['name' => $p['name']]);
        $agent->last_seen_at = now();
        $agent->ip_address = $request->ip();
        // Nur überschreiben, was mitgeschickt wurde (claim/result schicken nicht alles)
        foreach (['bandbreite', 'druckerstatus', 'version'] as $feld) {
            if ($request->has($feld)) {
                $agent->{$feld} = $p[$feld] ?? null;
            }
        }
        $agent->save();

        return $agent;
    }
}
