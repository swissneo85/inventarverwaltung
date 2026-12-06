<?php

namespace App\Mcp\Tools;

use App\Actions\ActionException;
use App\Actions\Images\StoreImageFromUrl;
use App\Mcp\Support\Darstellung;
use App\Support\IdResolver;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\RateLimiter;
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
    public const PRO_MINUTE = 10;

    public function __construct(private StoreImageFromUrl $store) {}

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

        $schluessel = 'mcp-foto-von-url:'.$user->id;
        if (RateLimiter::tooManyAttempts($schluessel, self::PRO_MINUTE)) {
            $sekunden = RateLimiter::availableIn($schluessel);
            throw new ActionException('Zu viele Produktbilder in kurzer Zeit (höchstens '.self::PRO_MINUTE." pro Minute). Bitte in {$sekunden} Sekunden weitermachen.", 429);
        }
        RateLimiter::hit($schluessel, 60);

        $titelbild = filter_var($p['als_titelbild'] ?? false, FILTER_VALIDATE_BOOLEAN);
        try {
            ['foto' => $foto, 'breite' => $breite, 'hoehe' => $hoehe] = $this->store->handle(
                $item, trim($p['url']), $p['quelle'] ?? null, $titelbild,
            );
        } catch (ActionException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Keine technischen Details an Claude; Einzelheiten stehen im Log.
            report($e);
            throw new ActionException('Das Bild konnte wegen eines internen Fehlers nicht gespeichert werden.', 500);
        }

        $anzahl = $item->images()->count();
        $groesse = Darstellung::dateigroesse($foto->size);
        $text = "Foto {$foto->id} zu {$item->display_id} {$item->name} hinzugefügt, als Produktbild gespeichert"
            ." ({$breite} × {$hoehe} px, {$groesse}".($foto->quelle ? ", Quelle: {$foto->quelle}" : '').').'
            .($titelbild ? ' Es ist jetzt das Titelbild.' : '')
            ." {$item->display_id} hat jetzt {$anzahl} ".($anzahl === 1 ? 'Foto' : 'Fotos').'.';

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
