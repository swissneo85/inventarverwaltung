<?php

namespace App\Mcp\Tools;

use App\Actions\ActionException;
use App\Actions\Images\StoreImageFromUrl;
use App\Mcp\Support\Darstellung;
use App\Support\IdResolver;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use App\Support\Bildabruf\UploadKontingent;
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
    des Bildes selbst übergeben, nicht die der Produktseite. Höchstens 10 Bilder pro Minute.
    TXT)]
#[IsOpenWorld]
class FotoVonUrlHinzufuegen extends SchreibendesWerkzeug
{
    public const PRO_MINUTE = UploadKontingent::MAX;

    public function __construct(private StoreImageFromUrl $store, private UploadKontingent $kontingent) {}

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $p = $request->validate([
            'gegenstand' => 'required',
            'url' => 'required|string|max:2048',
            'quelle' => 'nullable|string|max:200',
            'als_titelbild' => 'nullable|boolean',
        ], [
            'url.required' => 'url fehlt: die direkte Bild-Adresse (https://…).',
            'url.max' => 'Die Adresse ist zu lang.',
            'quelle.max' => 'quelle: höchstens 200 Zeichen.',
            'als_titelbild.boolean' => 'als_titelbild: true oder false.',
        ]);

        $user = $this->benutzer($request);
        $item = IdResolver::itemOrFail($p['gegenstand'], $user);

        // Platz vor dem Download reservieren; nur ein erfolgreicher Upload behält ihn.
        $reservierung = $this->kontingent->reservieren($user->id);
        $titelbild = filter_var($p['als_titelbild'] ?? false, FILTER_VALIDATE_BOOLEAN);
        try {
            ['foto' => $foto, 'breite' => $breite, 'hoehe' => $hoehe] = $this->store->handle(
                $item, trim($p['url']), $p['quelle'] ?? null, $titelbild,
            );
        } catch (ActionException $e) {
            $this->kontingent->freigeben($user->id, $reservierung);
            throw new ActionException($e->getMessage().' '.$this->kontingent->hinweis($user->id), $e->getCode());
        } catch (\Throwable $e) {
            $this->kontingent->freigeben($user->id, $reservierung);
            // Keine technischen Details an Claude; Einzelheiten stehen im Log.
            report($e);
            throw new ActionException('Das Bild konnte wegen eines internen Fehlers nicht gespeichert werden.', 500);
        }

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
            'kontingent' => ['frei' => $this->kontingent->frei($user->id), 'max' => UploadKontingent::MAX, 'fenster_sekunden' => UploadKontingent::FENSTER],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'gegenstand' => $schema->string()->required()->description('Kennung des Gegenstands: I42 oder 42'),
            'url' => $schema->string()->required()->description('Direkte https-Adresse des Bildes (JPEG, PNG, WebP oder GIF), nicht die Produktseite'),
            'quelle' => $schema->string()->description('Woher das Bild stammt, z. B. «Galaxus Produktbild»'),
            'als_titelbild' => $schema->boolean()->description('Als erstes Foto (Titelbild) einordnen, Standard false'),
        ];
    }
}
