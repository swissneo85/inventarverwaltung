<?php

namespace App\Mcp\Tools;

use App\Actions\ActionException;
use App\Models\ItemImage;
use App\Support\IdResolver;
use App\Support\ResizedImage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('fotos-anzeigen')]
#[Title('Fotos eines Gegenstands anzeigen')]
#[Description(<<<'TXT'
    Zeigt die Fotos eines Gegenstands als Bilder, damit du sie ansehen kannst. Benutze es für Fragen wie
    «Wie sieht I57 aus?», «Zeig mir die Bohrmaschine» oder um einen Inbox-Eintrag anhand der Fotos zu erkennen
    (Marke, Modell, Typenschild). Standard: die ersten 3 Fotos in mittlerer Grösse (1024 px).
    Weitere Fotos mit ab (z. B. ab=4). Klein (512 px) reicht für einen Überblick.
    TXT)]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class FotosAnzeigen extends InventarTool
{
    public function __construct(private ResizedImage $resized) {}

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $p = $request->validate([
            'gegenstand' => 'required',
            'max' => 'nullable|integer|min:1|max:6',
            'ab' => 'nullable|integer|min:1',
            'groesse' => 'nullable|in:klein,mittel',
        ], ['groesse.in' => 'groesse: klein oder mittel.', 'max.max' => 'Höchstens 6 Fotos pro Aufruf.']);

        $item = IdResolver::itemOrFail($p['gegenstand'], $this->benutzer($request));
        $max = (int) ($p['max'] ?? 3);
        $ab = (int) ($p['ab'] ?? 1);
        $kante = ($p['groesse'] ?? 'mittel') === 'klein' ? ResizedImage::KLEIN : ResizedImage::MITTEL;

        $alle = $item->images()->get();
        if ($alle->isEmpty()) {
            throw new ActionException("{$item->display_id} {$item->name} hat keine Fotos.", 404);
        }
        if ($ab > $alle->count()) {
            throw new ActionException("{$item->display_id} hat nur {$alle->count()} Fotos.", 422);
        }

        $auswahl = $alle->slice($ab - 1, $max)->values();
        $bis = $ab + $auswahl->count() - 1;

        $bilder = [];
        $fehler = [];
        foreach ($auswahl as $foto) {
            /** @var ItemImage $foto */
            try {
                $bilder[] = Response::image($this->resized->jpeg($foto, $kante), 'image/jpeg');
            } catch (ActionException $e) {
                $fehler[] = "Foto {$foto->id}: {$e->getMessage()}";
            }
        }

        $text = "{$item->display_id} {$item->name}: Fotos {$ab}–{$bis} von {$alle->count()} (IDs ".$auswahl->pluck('id')->implode(', ').')';
        if ($bis < $alle->count()) {
            $text .= ". Weitere mit ab=".($bis + 1);
        }
        if ($fehler !== []) {
            $text .= "\n".implode("\n", $fehler);
        }

        return Response::make([Response::text($text), ...$bilder])->withStructuredContent([
            'gegenstand' => $item->display_id,
            'fotos_total' => $alle->count(),
            'gezeigt' => $auswahl->pluck('id')->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'gegenstand' => $schema->string()->required()->description('Kennung des Gegenstands: I42 oder 42'),
            'max' => $schema->integer()->min(1)->max(6)->description('Wie viele Fotos, Standard 3, höchstens 6'),
            'ab' => $schema->integer()->min(1)->description('Ab dem wievielten Foto, Standard 1'),
            'groesse' => $schema->string()->enum(['klein', 'mittel'])->description('klein (512 px) oder mittel (1024 px, Standard)'),
        ];
    }
}
