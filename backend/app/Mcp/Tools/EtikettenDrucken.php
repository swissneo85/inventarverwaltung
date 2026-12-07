<?php

namespace App\Mcp\Tools;

use App\Actions\ActionException;
use App\Actions\Druck\DruckauftragErstellen;
use App\Actions\Druck\EtikettZiele;
use App\Models\PrintAgent;
use App\Models\PrintJob;
use App\Models\PrintListItem;
use App\Models\User;
use App\Support\Etiketten\Vorlagen;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('etiketten-drucken')]
#[Title('Etiketten drucken')]
#[Description(<<<'TXT'
    Druckt Etiketten mit QR-Code für Gegenstände (I42), Boxen (B10) und Räume (R3), gemischt möglich, auf dem
    Brother-Etikettendrucker an Peters PC. Alle Etiketten eines Aufrufs kommen auf einen Streifen
    (Halbschnitt dazwischen, Vollschnitt am Ende). Der QR-Code enthält nur die Kennung.
    ziel=sofort (Standard) legt einen Druckauftrag an; ist der PC aus, wartet er in der Warteschlange.
    ziel=druckliste setzt die Etiketten nur auf die persönliche Druckliste (zum Sammeln, Druck später).
    aus_druckliste=true druckt statt kennungen die ganze Druckliste und leert sie.
    Unbekannte Kennungen werden mit Vorschlägen gemeldet, die übrigen trotzdem gedruckt.
    Vorlagen: nur_qr (nur QR-Code), qr_kennung (QR + Kennung), qr_angaben (QR + Name, Marke/Modell, Ort; Standard).
    Auf 12-mm-Band wird qr_angaben zu qr_kennung. Ohne bandbreite gilt das eingelegte Band.
    Etiketten für alles ohne Etikett: zuerst mit gegenstaende-suchen ohne_etikett=true (oder boxen-/raeume-auflisten) suchen.
    TXT)]
#[IsOpenWorld(false)]
class EtikettenDrucken extends SchreibendesWerkzeug
{
    public function __construct(private EtikettZiele $ziele, private DruckauftragErstellen $erstellen) {}

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $p = $request->validate([
            'kennungen' => 'nullable|array|max:'.config('etiketten.max_etiketten'),
            'kennungen.*' => 'string|max:100',
            'aus_druckliste' => 'nullable|boolean',
            'vorlage' => 'nullable|string|in:'.implode(',', Vorlagen::ALLE),
            'bandbreite' => 'nullable|integer|in:'.implode(',', Vorlagen::bandbreiten()),
            'ziel' => 'nullable|string|in:sofort,druckliste',
            'inhaltsvermerk' => 'nullable|string|max:120',
            'schnitt' => 'nullable|string|in:'.implode(',', PrintJob::SCHNITTE),
        ], [
            'kennungen.max' => 'Höchstens :max Etiketten auf einmal.',
            'vorlage.in' => 'Unbekannte Vorlage. Erlaubt: '.implode(', ', Vorlagen::ALLE).'.',
            'bandbreite.in' => 'Bandbreite nicht unterstützt. Erlaubt: '.implode(', ', Vorlagen::bandbreiten()).' mm.',
            'ziel.in' => 'ziel muss «sofort» oder «druckliste» sein.',
        ]);
        $user = $this->benutzer($request);
        $ausListe = (bool) ($p['aus_druckliste'] ?? false);
        $kennungen = array_values(array_filter(array_map('trim', $p['kennungen'] ?? []), fn ($k) => $k !== ''));
        $ziel = $p['ziel'] ?? 'sofort';

        if ($ausListe && ($kennungen !== [] || $ziel === 'druckliste')) {
            throw new ActionException('aus_druckliste=true druckt die Druckliste; dann keine kennungen und nicht ziel=druckliste angeben.', 422);
        }
        if (! $ausListe && $kennungen === []) {
            throw new ActionException('Bitte kennungen angeben (z. B. ["I42", "B10"]) oder aus_druckliste=true.', 422);
        }

        if ($ausListe) {
            return $this->druckeListe($user, $p);
        }

        // Doppelte weg (I42 und i42 sind dasselbe Etikett)
        $kennungen = collect($kennungen)->unique(fn ($k) => ($t = EtikettZiele::zerlegen($k)) ? implode(':', $t) : mb_strtolower($k))->values()->all();
        ['gefunden' => $gefunden, 'fehlend' => $fehlend] = $this->ziele->ausKennungen($user, $kennungen);
        $fehltText = $this->fehlendText($user, $fehlend);

        if ($gefunden === []) {
            throw new ActionException("Nichts gedruckt: keine der Kennungen gefunden.\n".$fehltText['text'], 404);
        }

        $vermerk = filled($p['inhaltsvermerk'] ?? null) ? trim($p['inhaltsvermerk']) : null;
        if ($vermerk !== null) {
            $gefunden = array_map(fn ($z) => ['override' => $vermerk] + $z, $gefunden);
        }

        if ($ziel === 'druckliste') {
            return $this->aufDruckliste($user, $gefunden, $vermerk, $fehltText);
        }

        return $this->drucken($user, $p, $gefunden, $fehltText);
    }

    /** @param  list<array{art: string, ziel: \Illuminate\Database\Eloquent\Model, override: ?string}>  $gefunden */
    private function drucken(User $user, array $p, array $gefunden, array $fehlt, ?\Closure $danach = null): ResponseFactory
    {
        $agent = PrintAgent::aktuell();
        $online = (bool) $agent?->istOnline();
        $band = (int) ($p['bandbreite'] ?? ($agent?->bandbreite ?: config('etiketten.standard_bandbreite')));

        $ergebnis = DB::transaction(function () use ($user, $p, $band, $gefunden, $danach) {
            $ergebnis = $this->erstellen->handle($user, 'mcp', $p['vorlage'] ?? Vorlagen::QR_ANGABEN, $band, $gefunden, $p['schnitt'] ?? 'kette');
            $danach && $danach();

            return $ergebnis;
        });
        $auftrag = $ergebnis['auftrag'];
        $anzahl = $auftrag->items->count();

        $zeilen = [($anzahl === 1 ? '1 Etikett' : "{$anzahl} Etiketten")." als Auftrag #{$auftrag->id} auf {$band}-mm-Band, Vorlage {$auftrag->vorlage}: "
            .$auftrag->items->pluck('kennung')->implode(', ')];

        if (! $online) {
            $zeilen[] = 'Drucker-PC ist offline: Der Auftrag wartet in der Warteschlange und wird gedruckt, sobald der PC läuft.';
        } elseif ($agent->bandbreite && $agent->bandbreite !== $band) {
            $zeilen[] = "Achtung: Eingelegt ist {$agent->bandbreite}-mm-Band. Der Auftrag wartet, bis {$band}-mm-Band eingelegt ist.";
        } else {
            $zeilen[] = 'Drucker ist bereit, der Auftrag wird gleich gedruckt. Stand mit druckstatus.';
        }
        array_push($zeilen, ...$ergebnis['hinweise']);
        if ($fehlt['text'] !== '') {
            $zeilen[] = $fehlt['text'];
        }

        return $this->antwort(implode("\n", $zeilen), [
            'auftrag' => $auftrag->kurz(),
            'anzahl' => $anzahl,
            'agent_online' => $online,
            'eingelegtes_band' => $agent?->bandbreite,
            'hinweise' => $ergebnis['hinweise'],
            'nicht_gefunden' => $fehlt['daten'],
        ]);
    }

    /** Die ganze Druckliste drucken und danach leeren. */
    private function druckeListe(User $user, array $p): ResponseFactory
    {
        $eintraege = PrintListItem::where('user_id', $user->id)->orderBy('id')->get();
        $gefunden = [];
        foreach ($eintraege as $e) {
            // Inzwischen gelöschte oder unsichtbare Ziele überspringen
            if ($z = $this->ziele->laden($user, $e->art, $e->ziel_id)) {
                $gefunden[] = ['art' => $e->art, 'ziel' => $z, 'override' => $e->override_text];
            }
        }

        if ($gefunden === []) {
            throw new ActionException('Die Druckliste ist leer.', 422);
        }

        $ids = $eintraege->pluck('id');

        return $this->drucken($user, $p, $gefunden, ['text' => '', 'daten' => []],
            fn () => PrintListItem::whereIn('id', $ids)->delete());
    }

    /** @param  list<array{art: string, ziel: \Illuminate\Database\Eloquent\Model, override: ?string}>  $gefunden */
    private function aufDruckliste(User $user, array $gefunden, ?string $vermerk, array $fehlt): ResponseFactory
    {
        $neu = 0;
        foreach ($gefunden as $z) {
            $eintrag = PrintListItem::firstOrCreate(['user_id' => $user->id, 'art' => $z['art'], 'ziel_id' => $z['ziel']->id]);
            $neu += $eintrag->wasRecentlyCreated ? 1 : 0;
            if ($vermerk !== null) {
                $eintrag->update(['override_text' => $vermerk]);
            }
        }

        $total = PrintListItem::where('user_id', $user->id)->count();
        $kennungen = array_map(fn ($z) => EtikettZiele::kennung($z['art'], $z['ziel']->id), $gefunden);
        $schon = count($gefunden) - $neu;

        $zeilen = ["{$neu} auf die Druckliste gesetzt".($schon ? " ({$schon} schon drauf)" : '').': '.implode(', ', $kennungen)
            .". Auf der Druckliste: {$total}. Drucken mit etiketten-drucken aus_druckliste=true oder in der Web-App unter Druckliste."];
        if ($fehlt['text'] !== '') {
            $zeilen[] = $fehlt['text'];
        }

        return $this->antwort(implode("\n", $zeilen), [
            'neu' => $neu,
            'schon_drauf' => $schon,
            'druckliste_anzahl' => $total,
            'kennungen' => $kennungen,
            'nicht_gefunden' => $fehlt['daten'],
        ]);
    }

    /**
     * @param  list<string>  $fehlend
     * @return array{text: string, daten: list<array{kennung: string, vorschlaege: list<string>}>}
     */
    private function fehlendText(User $user, array $fehlend): array
    {
        if ($fehlend === []) {
            return ['text' => '', 'daten' => []];
        }

        $daten = [];
        $zeilen = ['Nicht gefunden (nicht gedruckt):'];
        foreach ($fehlend as $k) {
            $vorschlaege = $this->ziele->vorschlaege($user, $k);
            $daten[] = ['kennung' => $k, 'vorschlaege' => $vorschlaege];
            $zeilen[] = "- «{$k}»".($vorschlaege ? ' – meintest du: '.implode(', ', $vorschlaege).'?' : (ctype_digit($k) ? ' – keine I/B/R mit dieser Zahl' : ''));
        }

        return ['text' => implode("\n", $zeilen), 'daten' => $daten];
    }

    protected function protokollZusammenfassung(array $daten): ?string
    {
        return isset($daten['auftrag']) ? "Auftrag #{$daten['auftrag']['id']}: {$daten['anzahl']} Etiketten" : null;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'kennungen' => $schema->array()->items($schema->string())
                ->description('Kennungen, gemischt: ["I42", "B10", "R3"], höchstens 100. Reihenfolge = Reihenfolge auf dem Streifen.'),
            'aus_druckliste' => $schema->boolean()->description('true: die eigene Druckliste drucken (statt kennungen) und danach leeren'),
            'vorlage' => $schema->string()->enum(Vorlagen::ALLE)->description('nur_qr | qr_kennung | qr_angaben (Standard)'),
            'bandbreite' => $schema->integer()->enum(Vorlagen::bandbreiten())->description('Band in mm. Standard: das eingelegte Band'),
            'ziel' => $schema->string()->enum(['sofort', 'druckliste'])->description('sofort (Standard): Druckauftrag. druckliste: nur vormerken'),
            'inhaltsvermerk' => $schema->string()->description('Text statt des Namens auf allen Etiketten dieses Aufrufs, z. B. Inhalt einer Box («Weihnachtsdeko»). Höchstens 120 Zeichen.'),
            'schnitt' => $schema->string()->enum(PrintJob::SCHNITTE)->description('kette (Standard): ein Streifen mit Halbschnitten. einzeln: jedes Etikett abgeschnitten'),
        ];
    }
}
