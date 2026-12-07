<?php

namespace App\Http\Controllers\Api;

use App\Actions\Druck\AgentAuftraege;
use App\Actions\Druck\DruckauftragErstellen;
use App\Actions\Druck\EtikettenRendern;
use App\Actions\Druck\EtikettZiele;
use App\Models\PrintAgent;
use App\Models\PrintJob;
use App\Models\PrintListItem;
use App\Support\Etiketten\Etikettinhalt;
use App\Support\Etiketten\GerendertesEtikett;
use App\Support\Etiketten\Vorlagen;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Etikettendruck in der Web-App: Druckliste, Vorschau, Aufträge, Agent-Status.
 * Lesen (Status) für alle, alles andere ab Editor (routes/api.php).
 */
class DruckController extends BaseApiController
{
    public function __construct(private EtikettZiele $ziele) {}

    /** Agent online?, eingelegtes Band, letzte Aufträge, Auswahl für die Oberfläche. */
    public function status(AgentAuftraege $auftraege)
    {
        $auftraege->abgelaufeneZuruecksetzen();
        $agent = PrintAgent::statusDaten();

        return $this->success([
            'agent' => $agent,
            'auftraege' => PrintJob::with('user:id,name')->withCount('items')
                ->latest('id')->limit(10)->get()->map->kurz(),
            'offen' => PrintJob::whereIn('status', [PrintJob::PENDING, PrintJob::PRINTING])->count(),
            // Wartende Aufträge je Band, z. B. {"12": 2}: Der Agent holt nur passende ab
            'offen_nach_band' => PrintJob::where('status', PrintJob::PENDING)
                ->selectRaw('bandbreite, count(*) as anzahl')->groupBy('bandbreite')
                ->pluck('anzahl', 'bandbreite'),
            'vorlagen' => collect(Vorlagen::NAMEN)->map(fn ($name, $id) => ['id' => $id, 'name' => $name])->values(),
            'bandbreiten' => Vorlagen::bandbreiten(),
            'standard_bandbreite' => $agent['bandbreite'] ?? config('etiketten.standard_bandbreite'),
            // Neue Druck-Agents, die auf die Zulassung warten (nur für Admins)
            'kopplungen' => request()->user()?->isAdmin()
                ? PrintAgent::wartend()->latest('id')->get()->map->verwaltung()->values()
                : [],
            'agent_download' => config('etiketten.agent_download'),
        ]);
    }

    // ─── Druck-Agents (Kopplung) ────────────────────────────────────────

    /** Alle Agents für die Verwaltung: wartende, zugelassene, abgelehnte. */
    public function agents()
    {
        return $this->success(PrintAgent::orderByRaw('zugelassen_am is not null')->latest('id')->get()->map->verwaltung()->values());
    }

    public function zulassen(Request $request, int $id)
    {
        $agent = PrintAgent::findOrFail($id);
        $agent->forceFill(['zugelassen_am' => now(), 'zugelassen_von' => $request->user()->id, 'abgelehnt_am' => null])->save();

        return $this->success($agent->verwaltung(), "Drucker «{$agent->name}» zugelassen");
    }

    /** Ablehnen: Der Eintrag bleibt, damit dieselbe exe nicht wieder als neu erscheint. */
    public function ablehnen(int $id)
    {
        $agent = PrintAgent::findOrFail($id);
        $agent->forceFill(['abgelehnt_am' => now(), 'zugelassen_am' => null, 'zugelassen_von' => null])->save();

        return $this->success($agent->verwaltung(), "Drucker «{$agent->name}» abgelehnt");
    }

    /** Entfernen: Das Token ist ungültig; die exe muss sich neu koppeln. */
    public function agentEntfernen(int $id)
    {
        $agent = PrintAgent::findOrFail($id);
        $agent->delete();

        return $this->success([], "Drucker «{$agent->name}» entfernt");
    }

    /** Eingelegtes Band einstellen, falls der Treiber es nicht meldet (leer = nicht eingestellt). */
    public function bandEinstellen(Request $request, int $id)
    {
        $p = $request->validate(['bandbreite' => ['nullable', 'integer', Rule::in(Vorlagen::bandbreiten())]]);
        $agent = PrintAgent::zugelassen()->findOrFail($id);
        $agent->update(['bandbreite_eingestellt' => $p['bandbreite'] ?? null]);

        return $this->success(PrintAgent::statusDaten(), $agent->bandbreite_eingestellt
            ? "Eingelegtes Band: {$agent->bandbreite_eingestellt} mm"
            : 'Eingelegtes Band zurückgesetzt');
    }

    /** Die eigene Druckliste mit Kennung und Name je Eintrag. */
    public function liste(Request $request)
    {
        return $this->success($this->listeDaten($request));
    }

    /** Einträge hinzufügen (doppelte werden ignoriert). */
    public function hinzufuegen(Request $request)
    {
        $p = $request->validate([
            'eintraege' => 'required|array|min:1|max:'.config('etiketten.max_etiketten'),
            'eintraege.*.art' => ['required', Rule::in(EtikettZiele::ARTEN)],
            'eintraege.*.id' => 'required|integer',
        ]);
        $user = $request->user();

        // Prüft auch, ob es die Ziele gibt und der Benutzer sie sehen darf
        $this->ziele->ausEintraegen($user, $p['eintraege']);

        $neu = 0;
        foreach ($p['eintraege'] as $e) {
            $eintrag = PrintListItem::firstOrCreate(['user_id' => $user->id, 'art' => $e['art'], 'ziel_id' => (int) $e['id']]);
            $neu += $eintrag->wasRecentlyCreated ? 1 : 0;
        }

        $daten = $this->listeDaten($request);
        $doppelt = count($p['eintraege']) - $neu;
        $meldung = match ($neu) {
            0 => 'Schon auf der Druckliste',
            1 => '1 Etikett auf die Druckliste gesetzt',
            default => "{$neu} Etiketten auf die Druckliste gesetzt",
        };
        if ($doppelt > 0 && $neu > 0) {
            $meldung .= " ({$doppelt} schon drauf)";
        }

        return $this->success($daten, $meldung);
    }

    /** Override-Text eines Eintrags ändern (leer = Standard). */
    public function aendern(Request $request, int $id)
    {
        $p = $request->validate(['override_text' => 'nullable|string|max:120']);

        $eintrag = PrintListItem::where('user_id', $request->user()->id)->findOrFail($id);
        $text = trim((string) ($p['override_text'] ?? ''));
        $eintrag->update(['override_text' => $text === '' ? null : $text]);

        return $this->success($this->listeDaten($request));
    }

    public function entfernen(Request $request, int $id)
    {
        PrintListItem::where('user_id', $request->user()->id)->findOrFail($id)->delete();

        return $this->success($this->listeDaten($request));
    }

    public function leeren(Request $request)
    {
        PrintListItem::where('user_id', $request->user()->id)->delete();

        return $this->success([], 'Druckliste geleert');
    }

    /**
     * Vorschau: dieselben PNGs, die gedruckt würden.
     * eintraege: [{art, id, override_text?}]
     */
    public function vorschau(Request $request, EtikettenRendern $rendern)
    {
        $p = $this->validiereAuftrag($request);

        $ergebnis = $rendern->handle($this->ziele->ausEintraegen($request->user(), $p['eintraege']), $p['vorlage'], (int) $p['bandbreite']);

        return $this->success([
            'vorlage' => $ergebnis['vorlage'],
            'hinweise' => $ergebnis['hinweise'],
            'etiketten' => array_map(fn (GerendertesEtikett $e) => [
                'kennung' => $e->kennung,
                'bild' => $e->dataUri(),
                'breite_px' => $e->breite,
                'hoehe_px' => $e->hoehe,
                'breite_mm' => $e->breiteMm(),
                'zeilen' => $e->zeilen,
            ], $ergebnis['etiketten']),
        ]);
    }

    /**
     * Auftrag erstellen. aus_liste=true: die gedruckten Einträge verlassen die Druckliste.
     */
    public function drucken(Request $request, DruckauftragErstellen $erstellen)
    {
        $p = $this->validiereAuftrag($request) + $request->validate([
            'schnitt' => ['nullable', Rule::in(PrintJob::SCHNITTE)],
            'aus_liste' => 'nullable|boolean',
        ]);
        $user = $request->user();

        $ergebnis = DB::transaction(function () use ($p, $user, $erstellen) {
            $ergebnis = $erstellen->handle(
                $user, 'web', $p['vorlage'], (int) $p['bandbreite'],
                $this->ziele->ausEintraegen($user, $p['eintraege']), $p['schnitt'] ?? 'kette',
            );

            if (! empty($p['aus_liste'])) {
                foreach ($p['eintraege'] as $e) {
                    PrintListItem::where(['user_id' => $user->id, 'art' => $e['art'], 'ziel_id' => (int) $e['id']])->delete();
                }
            }

            return $ergebnis;
        });

        $auftrag = $ergebnis['auftrag'];
        $online = PrintAgent::aktuell()?->istOnline();
        $anzahl = $auftrag->items->count();
        $meldung = ($anzahl === 1 ? '1 Etikett' : "{$anzahl} Etiketten").' in Auftrag #'.$auftrag->id
            .($online ? ', wird gedruckt' : ', liegt in der Warteschlange, bis der PC läuft');

        return $this->success([
            'auftrag' => $auftrag->kurz(),
            'hinweise' => $ergebnis['hinweise'],
            'agent_online' => (bool) $online,
        ], $meldung, 201);
    }

    /** Teststreifen zum Kalibrieren (Ruhezone 0/1/2, Zentrierung von «Nur QR»). */
    public function teststreifen(Request $request, DruckauftragErstellen $erstellen)
    {
        $p = $request->validate([
            'bandbreite' => ['required', 'integer', Rule::in(Vorlagen::bandbreiten())],
            'kennung' => ['nullable', 'string', 'regex:/^[IBR]\d{1,6}$/i'],
        ]);

        $auftrag = $erstellen->teststreifen($request->user(), (int) $p['bandbreite'], $p['kennung'] ?? 'I145');

        return $this->success(['auftrag' => $auftrag->kurz()], "Teststreifen als Auftrag #{$auftrag->id} angelegt", 201);
    }

    private function validiereAuftrag(Request $request): array
    {
        return $request->validate([
            'vorlage' => ['required', Rule::in(Vorlagen::ALLE)],
            'bandbreite' => ['required', 'integer', Rule::in(Vorlagen::bandbreiten())],
            'eintraege' => 'required|array|min:1|max:'.config('etiketten.max_etiketten'),
            'eintraege.*.art' => ['required', Rule::in(EtikettZiele::ARTEN)],
            'eintraege.*.id' => 'required|integer',
            'eintraege.*.override_text' => 'nullable|string|max:120',
        ]);
    }

    /** Einträge mit Kennung, Name und Standard-Text. Verschwundene Ziele fliegen raus. */
    private function listeDaten(Request $request): array
    {
        $user = $request->user();
        $daten = [];

        foreach (PrintListItem::where('user_id', $user->id)->orderBy('id')->get() as $eintrag) {
            $ziel = $this->ziele->laden($user, $eintrag->art, $eintrag->ziel_id);
            if (! $ziel) {
                $eintrag->delete();

                continue;
            }

            $inhalt = Etikettinhalt::aus($ziel);
            $daten[] = [
                'id' => $eintrag->id,
                'art' => $eintrag->art,
                'ziel_id' => $eintrag->ziel_id,
                'kennung' => $inhalt->kennung,
                'name' => $ziel->name,
                'standard_text' => $inhalt->zeilen[0] ?? null,
                'override_text' => $eintrag->override_text,
                'etikett_gedruckt_am' => $ziel->etikett_gedruckt_am?->toIso8601String(),
            ];
        }

        return $daten;
    }
}
