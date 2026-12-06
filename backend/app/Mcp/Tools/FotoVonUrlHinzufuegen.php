<?php

namespace App\Mcp\Tools;

use App\Actions\ActionException;
use App\Actions\Images\StoreImageFromUrl;
use App\Mcp\Support\Darstellung;
use App\Models\Item;
use App\Models\ItemImage;
use App\Models\User;
use App\Support\Bildabruf\UploadKontingent;
use App\Support\IdResolver;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('foto-von-url-hinzufuegen')]
#[Title('Produktbild von URL hinzufügen')]
#[Description(<<<'TXT'
    Lädt ein Produktbild von einer direkten Bild-Adresse (https, JPEG/PNG/WebP/GIF, höchstens 10 MB)
    und speichert es beim Gegenstand, gekennzeichnet als «Produktbild». Gedacht für Gegenstände ohne Foto
    (gegenstaende-suchen mit ohne_foto): mit Marke, Modell, Artikelnummer oder EAN aus gegenstand-anzeigen
    das Bild beim Händler oder Hersteller suchen (z. B. Galaxus, Digitec, Brack) und die Adresse
    des Bildes selbst übergeben, nicht die der Produktseite.
    Mehrere gleiche Geräte (z. B. 14× Shelly Plus 1PM Mini): EIN Aufruf mit gegenstaende statt gegenstand,
    bis 50 Kennungen. Das Bild wird dann nur einmal geladen und gespeichert und zählt als ein Upload.
    Kontingent: 10 erfolgreiche Uploads pro Minute (gleitend); jede Antwort nennt den Rest.
    TXT)]
#[IsOpenWorld]
class FotoVonUrlHinzufuegen extends SchreibendesWerkzeug
{
    public const PRO_MINUTE = UploadKontingent::MAX;

    public const MAX_GEGENSTAENDE = 50;

    public function __construct(private StoreImageFromUrl $store, private UploadKontingent $kontingent) {}

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $p = $request->validate([
            'gegenstand' => 'nullable',
            'gegenstaende' => 'nullable|array|max:'.self::MAX_GEGENSTAENDE,
            'gegenstaende.*' => 'required',
            'url' => 'required|string|max:2048',
            'quelle' => 'nullable|string|max:200',
            'als_titelbild' => 'nullable|boolean',
        ], [
            'gegenstaende.array' => 'gegenstaende: eine Liste von Kennungen, z. B. ["I12", "I13"].',
            'gegenstaende.max' => 'Höchstens '.self::MAX_GEGENSTAENDE.' Gegenstände pro Aufruf.',
            'url.required' => 'url fehlt: die direkte Bild-Adresse (https://…).',
            'url.max' => 'Die Adresse ist zu lang.',
            'quelle.max' => 'quelle: höchstens 200 Zeichen.',
            'als_titelbild.boolean' => 'als_titelbild: true oder false.',
        ]);

        $einzeln = isset($p['gegenstand']) && trim((string) $p['gegenstand']) !== '';
        $liste = ! empty($p['gegenstaende']);
        if ($einzeln && $liste) {
            throw new ActionException('Entweder gegenstand (ein Gegenstand) oder gegenstaende (mehrere gleiche Gegenstände) angeben, nicht beides.', 422);
        }
        if (! $einzeln && ! $liste) {
            throw new ActionException('Gegenstand fehlt: gegenstand (z. B. "I42") oder gegenstaende (z. B. ["I12", "I13"]) angeben.', 422);
        }

        $user = $this->benutzer($request);
        $url = trim($p['url']);
        $quelle = $p['quelle'] ?? null;
        $titelbild = filter_var($p['als_titelbild'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return $einzeln
            ? $this->einzeln($user, $p['gegenstand'], $url, $quelle, $titelbild)
            : $this->mehrere($user, $p['gegenstaende'], $url, $quelle, $titelbild);
    }

    private function einzeln(User $user, int|string $ref, string $url, ?string $quelle, bool $titelbild): ResponseFactory
    {
        $item = IdResolver::itemOrFail($ref, $user);

        ['foto' => $foto, 'breite' => $breite, 'hoehe' => $hoehe] = $this->mitKontingent(
            $user, fn () => $this->store->handle($item, $url, $quelle, $titelbild),
        );

        $anzahl = $item->images()->count();
        $groesse = Darstellung::dateigroesse($foto->size);
        $text = "Foto {$foto->id} zu {$item->display_id} {$item->name} hinzugefügt, als Produktbild gespeichert"
            ." ({$breite} × {$hoehe} px, {$groesse}".($foto->quelle ? ", Quelle: {$foto->quelle}" : '').').'
            .($titelbild ? ' Es ist jetzt das Titelbild.' : '')
            ." {$item->display_id} hat jetzt {$anzahl} ".($anzahl === 1 ? 'Foto' : 'Fotos').'. '
            .$this->kontingent->hinweis($user->id);

        return $this->antwort($text, [
            'gegenstand' => $item->display_id,
            'foto_id' => $foto->id,
            'breite' => $breite,
            'hoehe' => $hoehe,
            'groesse' => $groesse,
            'groesse_bytes' => (int) $foto->size,
            'format' => $foto->mime_type,
            'herkunft' => $foto->herkunft,
            'quelle' => $foto->quelle,
            'quelle_url' => $foto->quelle_url,
            'titelbild' => $titelbild,
            'fotos_total' => $anzahl,
            'kontingent' => $this->kontingentDaten($user),
        ]);
    }

    /** @param  list<int|string>  $refs */
    private function mehrere(User $user, array $refs, string $url, ?string $quelle, bool $titelbild): ResponseFactory
    {
        // Zuerst alle Kennungen auflösen; Unbekannte und Doppelte überspringen statt abbrechen.
        $items = [];
        $uebersprungen = [];
        foreach ($refs as $ref) {
            $ref = is_scalar($ref) ? trim((string) $ref) : '';
            try {
                $item = IdResolver::itemOrFail($ref, $user);
            } catch (ActionException $e) {
                $uebersprungen[] = ['gegenstand' => $ref, 'grund' => $this->ersterSatz($e->getMessage())];

                continue;
            }
            if (isset($items[$item->id])) {
                $uebersprungen[] = ['gegenstand' => $ref, 'grund' => "doppelt angegeben ({$item->display_id})"];

                continue;
            }
            $items[$item->id] = $item;
        }

        if ($items === []) {
            throw new ActionException("Keiner der Gegenstände kann ein Foto bekommen:\n".$this->skipZeilen($uebersprungen)
                ."\nNichts geladen. ".$this->kontingent->hinweis($user->id), 422);
        }

        $ergebnis = $this->mitKontingent($user, function () use ($items, $url, $quelle, $titelbild) {
            $ergebnis = $this->store->handleMehrere($items, $url, $quelle, $titelbild);
            if (! collect($ergebnis['fotos'])->contains(fn ($f) => $f instanceof ItemImage)) {
                throw new ActionException('Das Bild wurde geladen, liess sich aber bei keinem Gegenstand speichern.', 500);
            }

            return $ergebnis;
        });

        $zeilen = [];
        $liste = [];
        $gespeichert = 0;
        foreach ($items as $id => $item) {
            $foto = $ergebnis['fotos'][$id] ?? 'nicht gespeichert';
            if ($foto instanceof ItemImage) {
                $gespeichert++;
                $zeilen[] = "- {$item->display_id} {$item->name}: Foto {$foto->id}";
                $liste[] = ['gegenstand' => $item->display_id, 'foto_id' => $foto->id];
            } else {
                $zeilen[] = "- {$item->display_id} {$item->name}: übersprungen ({$foto})";
                $liste[] = ['gegenstand' => $item->display_id, 'uebersprungen' => $foto];
            }
        }
        foreach ($uebersprungen as $s) {
            $liste[] = ['gegenstand' => $s['gegenstand'], 'uebersprungen' => $s['grund']];
        }

        $groesse = Darstellung::dateigroesse($ergebnis['groesse']);
        $kopf = "Produktbild einmal geladen und {$gespeichert} ".($gespeichert === 1 ? 'Gegenstand' : 'Gegenständen')
            .' zugeordnet, als Produktbild gespeichert (eine gemeinsame Datei, '
            ."{$ergebnis['breite']} × {$ergebnis['hoehe']} px, {$groesse}".($quelle ? ', Quelle: '.trim($quelle) : '').').'
            .($titelbild ? ' Jeweils als Titelbild.' : '');
        $nichtGespeichert = count($liste) - $gespeichert;
        if ($nichtGespeichert > 0) {
            $kopf .= " {$nichtGespeichert} übersprungen.";
        }

        $text = $kopf."\n".implode("\n", $zeilen);
        if ($uebersprungen !== []) {
            $text .= "\n".$this->skipZeilen($uebersprungen);
        }
        $text .= "\n".$this->kontingent->hinweis($user->id);

        return $this->antwort($text, [
            'gespeichert' => $gespeichert,
            'uebersprungen' => $nichtGespeichert,
            'ergebnisse' => $liste,
            'breite' => $ergebnis['breite'],
            'hoehe' => $ergebnis['hoehe'],
            'groesse' => $groesse,
            'groesse_bytes' => $ergebnis['groesse'],
            'format' => $ergebnis['mime'],
            'herkunft' => ItemImage::HERKUNFT_PRODUKTBILD,
            'quelle' => $quelle !== null && trim($quelle) !== '' ? trim($quelle) : null,
            'quelle_url' => $url,
            'titelbild' => $titelbild,
            'kontingent' => $this->kontingentDaten($user),
        ]);
    }

    /**
     * Reserviert einen Kontingent-Platz, führt $arbeit aus und gibt den Platz bei
     * jedem Fehler wieder frei: nur erfolgreiche Uploads zählen.
     */
    private function mitKontingent(User $user, callable $arbeit): mixed
    {
        $reservierung = $this->kontingent->reservieren($user->id);

        try {
            return $arbeit();
        } catch (ActionException $e) {
            $this->kontingent->freigeben($user->id, $reservierung);
            throw new ActionException($e->getMessage().' '.$this->kontingent->hinweis($user->id), $e->getCode());
        } catch (\Throwable $e) {
            $this->kontingent->freigeben($user->id, $reservierung);
            // Keine technischen Details an Claude; Einzelheiten stehen im Log.
            report($e);
            throw new ActionException('Das Bild konnte wegen eines internen Fehlers nicht gespeichert werden. '.$this->kontingent->hinweis($user->id), 500);
        }
    }

    private function kontingentDaten(User $user): array
    {
        return ['frei' => $this->kontingent->frei($user->id), 'max' => UploadKontingent::MAX, 'fenster_sekunden' => UploadKontingent::FENSTER];
    }

    /** @param  list<array{gegenstand: string, grund: string}>  $uebersprungen */
    private function skipZeilen(array $uebersprungen): string
    {
        return implode("\n", array_map(
            fn ($s) => '- '.($s['gegenstand'] !== '' ? $s['gegenstand'] : '(leer)').": übersprungen ({$s['grund']})",
            $uebersprungen,
        ));
    }

    /** «Gegenstand «I999» nicht gefunden. Gegenstände werden …» → «Gegenstand «I999» nicht gefunden» */
    private function ersterSatz(string $text): string
    {
        return rtrim(preg_split('/(?<=\.)\s/u', $text, 2)[0], '.');
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'gegenstand' => $schema->string()->description('Kennung eines Gegenstands: I42 oder 42. Entweder gegenstand oder gegenstaende.'),
            'gegenstaende' => $schema->array()->items($schema->string())->max(self::MAX_GEGENSTAENDE)
                ->description('Für mehrere gleiche Gegenstände: Kennungen, z. B. ["I192", "I193"], höchstens 50. Ein Download, eine Datei, ein Upload im Kontingent.'),
            'url' => $schema->string()->required()->description('Direkte https-Adresse des Bildes (JPEG, PNG, WebP oder GIF), nicht die Produktseite'),
            'quelle' => $schema->string()->description('Woher das Bild stammt, z. B. «Galaxus Produktbild». Gilt für alle Gegenstände.'),
            'als_titelbild' => $schema->boolean()->description('Als erstes Foto (Titelbild) einordnen, Standard false. Gilt für alle Gegenstände.'),
        ];
    }
}
