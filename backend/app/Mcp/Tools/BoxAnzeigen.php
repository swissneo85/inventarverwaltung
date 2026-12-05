<?php

namespace App\Mcp\Tools;

use App\Actions\Items\SearchItems;
use App\Mcp\Support\Darstellung;
use App\Models\Item;
use App\Support\IdResolver;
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

#[Name('box-anzeigen')]
#[Title('Box anzeigen')]
#[Description('Zeigt eine Box mit Raum, Typ, Ort im Raum, Beschreibung und ihrem Inhalt (aktive Gegenstände, Zubehör ist beim jeweiligen Gegenstand gezählt).')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class BoxAnzeigen extends InventarTool
{
    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $p = $request->validate([
            'box' => 'required',
            'seite' => 'nullable|integer|min:1',
        ]);
        $user = $this->benutzer($request);

        $box = IdResolver::boxOrFail($p['box']);
        $box->load('room');

        $inhalt = app(SearchItems::class)->paginate($user, ['box_id' => $box->id, 'per_page' => 100, 'page' => $p['seite'] ?? 1]);
        $inhalt->getCollection()->loadCount(['images', 'childItems']);

        $zeilen = [Darstellung::boxZeile($box)];
        if ($box->box_type) {
            $zeilen[] = "Typ: {$box->box_type}";
        }
        if ($box->description) {
            $zeilen[] = "Beschreibung: {$box->description}";
        }

        if ($inhalt->total() === 0) {
            $zeilen[] = 'Die Box ist leer.';
        } else {
            $zeilen[] = 'Inhalt, '.$this->seitenhinweis($inhalt->currentPage(), $inhalt->lastPage(), $inhalt->total(), 'Gegenstände').':';
            foreach ($inhalt as $i) {
                $zeilen[] = '- '.$this->zeile($i);
            }
        }

        return $this->antwort(implode("\n", $zeilen), [
            'box' => Darstellung::boxKurz($box, $inhalt->total()) + ['beschreibung' => $box->description],
            'inhalt' => $inhalt->getCollection()->map(fn (Item $i) => Darstellung::gegenstandKurz($i) + ['zubehoer' => $i->child_items_count])->all(),
            'seite' => $inhalt->currentPage(),
            'seiten' => $inhalt->lastPage(),
        ]);
    }

    /** Wie gegenstandZeile, aber ohne Standort (der ist ja die Box). */
    private function zeile(Item $i): string
    {
        $teile = ["{$i->display_id} {$i->name}"];
        if ($mm = Darstellung::markeModell($i)) {
            $teile[] = $mm;
        }
        if ($i->category) {
            $teile[] = $i->category->name;
        }
        if ($i->child_items_count > 0) {
            $teile[] = "{$i->child_items_count} Zubehör";
        }
        if ($i->images_count > 0) {
            $teile[] = $i->images_count === 1 ? '1 Foto' : "{$i->images_count} Fotos";
        }

        return implode(' · ', $teile);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'box' => $schema->string()->required()->description('Box: B10, 10 oder eindeutiger Name'),
            'seite' => $schema->integer()->min(1)->description('Seite des Inhalts (100 pro Seite), Standard 1'),
        ];
    }
}
