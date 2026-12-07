<?php

namespace App\Http\Controllers\Api;

use App\Actions\Druck\AgentAuftraege;
use App\Actions\Druck\DruckauftragErstellen;
use App\Models\PrintAgent;
use App\Models\PrintJob;
use App\Models\PrintJobItem;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * API für den Druck-Agent (druck-agent.exe, Quellcode print-agent/). Geschützt durch
 * App\Http\Middleware\PrintAgentAuth (nur direkt aus dem LAN, eigenes Token pro Agent).
 * Der Agent fragt alle paar Sekunden nach (Polling), es gibt keine Verbindungen zum PC.
 */
class PrintAgentController extends BaseApiController
{
    /** So viele offene Kopplungsanfragen höchstens (Schutz vor Fluten aus dem LAN). */
    public const MAX_ANFRAGEN = 5;

    public function __construct(private AgentAuftraege $auftraege) {}

    /**
     * Kopplung: Die exe meldet sich mit ihrem selbst erzeugten Token. Unbekannt → neue
     * Anfrage, die ein Admin in der Web-App zulässt. Antwort immer mit dem Stand
     * (wartet | zugelassen | abgelehnt); die exe fragt nach, bis sie zugelassen ist.
     */
    public function pair(Request $request)
    {
        $p = $request->validate([
            'token' => 'required|string|min:32|max:128',
            'name' => 'required|string|max:100',
            'drucker' => 'nullable|string|max:255',
            'version' => 'nullable|string|max:32',
        ]);

        $agent = PrintAgent::mitToken($p['token']);
        if (! $agent) {
            if (PrintAgent::wartend()->count() >= self::MAX_ANFRAGEN) {
                return $this->error('Zu viele offene Kopplungsanfragen. Bitte zuerst in der Web-App zulassen oder ablehnen.', 429);
            }
            $agent = new PrintAgent(['token_hash' => PrintAgent::hash($p['token'])]);
        }

        $agent->fill([
            'name' => $p['name'],
            'drucker' => $p['drucker'] ?? $agent->drucker,
            'version' => $p['version'] ?? $agent->version,
            'ip_address' => $request->server('REMOTE_ADDR'),
            'last_seen_at' => now(),
        ])->save();

        return $this->success(['kopplung' => $agent->kopplung(), 'agent_id' => $agent->id], match ($agent->kopplung()) {
            'zugelassen' => 'Zugelassen',
            'abgelehnt' => 'Abgelehnt',
            default => 'Wartet auf Zulassung in der Web-App (Druckliste)',
        });
    }

    /** Lebenszeichen mit gemeldetem Band, Druckerstatus und Version. */
    public function heartbeat(Request $request)
    {
        $agent = $this->agent($request);

        return $this->success([
            'offen' => PrintJob::where('status', PrintJob::PENDING)->count(),
            'bandbreite' => $agent->bandEffektiv(),
            'bandbreite_eingestellt' => $agent->bandbreite_eingestellt,
            'server_zeit' => now()->toIso8601String(),
        ]);
    }

    /**
     * Ältesten wartenden Auftrag holen, nur für das eingelegte Band (vom Treiber gemeldet,
     * sonst in der Web-App eingestellt). 204 = nichts zu tun.
     */
    public function claim(Request $request)
    {
        $agent = $this->agent($request);
        $band = $request->validate(['bandbreite' => 'nullable|integer|min:3|max:36'])['bandbreite']
            ?? $agent->bandbreite_eingestellt;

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

    /** Teststreifen aus dem Tray-Menü der exe, für das eingelegte Band. */
    public function teststreifen(Request $request, DruckauftragErstellen $erstellen)
    {
        $agent = $this->agent($request);
        $band = $agent->bandEffektiv() ?: (int) config('etiketten.standard_bandbreite');

        $auftrag = $erstellen->teststreifen(User::find($agent->zugelassen_von), $band, quelle: 'agent');

        return $this->success(['auftrag' => $auftrag->kurz()], "Teststreifen als Auftrag #{$auftrag->id} auf {$band}-mm-Band", 201);
    }

    /** Der zugelassene Agent (aus der Middleware); jeder Aufruf zählt als Lebenszeichen. */
    private function agent(Request $request): PrintAgent
    {
        $p = $request->validate([
            'name' => 'nullable|string|max:100',
            'drucker' => 'nullable|string|max:255',
            'bandbreite' => 'nullable|integer|min:3|max:36',
            'druckerstatus' => 'nullable|string|max:255',
            'version' => 'nullable|string|max:32',
        ]);

        /** @var PrintAgent $agent */
        $agent = $request->attributes->get('print_agent');
        $agent->last_seen_at = now();
        $agent->ip_address = $request->server('REMOTE_ADDR');
        // Nur überschreiben, was mitgeschickt wurde (claim/result schicken nicht alles)
        foreach (['name', 'drucker', 'bandbreite', 'druckerstatus', 'version'] as $feld) {
            if ($request->has($feld) && ($feld !== 'name' || filled($p['name']))) {
                $agent->{$feld} = $p[$feld] ?? null;
            }
        }
        $agent->save();

        return $agent;
    }
}
