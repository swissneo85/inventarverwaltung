<?php

namespace App\Mcp\Tools;

use App\Actions\Items\SearchItems;
use App\Mcp\Support\Darstellung;
use App\Models\Box;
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

#[Name('raum-anzeigen')]
#[Title('Raum anzeigen')]
#[Description('Zeigt einen Raum: seine Boxen (mit Anzahl Gegenstände) und die Gegenstände, die lose im Raum liegen. Den Inhalt einer Box zeigt box-anzeigen.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class RaumAnzeigen extends InventarTool
{
    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $p = $request->validate([
            'raum' => 'required',
            'seite' => 'nullable|integer|min:1',
        ]);
        $user = $this->benutzer($request);

        $raum = IdResolver::roomOrFail($p['raum']);

        $boxen = $raum->boxes()->with('room')
            ->withCount(['items' => fn ($q) => $q->visibleToUser($user)->where('status', 'aktiv')])
            ->ordered()->get();

        // Lose im Raum: room_id gesetzt, nicht in einer Box, kein Zubehör
        $lose = app(SearchItems::class)->baseQuery($user, ['room_id' => $raum->id])
            ->whereNull('box_id')->where('is_in_inbox', false)->topLevel()
            ->with('category')->withCount(['images', 'childItems'])
            ->orderBy('name')
            ->paginate(100, ['*'], 'page', $p['seite'] ?? 1);

        $zeilen = ["{$raum->display_id} {$raum->name}"];
        if ($raum->description) {
            $zeilen[] = "Beschreibung: {$raum->description}";
        }

        $zeilen[] = $boxen->isEmpty() ? 'Boxen: keine' : "Boxen ({$boxen->count()}):";
        foreach ($boxen as $b) {
            $zeilen[] = "- {$b->display_id} {$b->name}".($b->location_detail ? " ({$b->location_detail})" : '')." · {$b->items_count} Gegenstände";
        }

        if ($lose->total() === 0) {
            $zeilen[] = 'Lose im Raum: nichts';
        } else {
            $zeilen[] = 'Lose im Raum, '.$this->seitenhinweis($lose->currentPage(), $lose->lastPage(), $lose->total(), 'Gegenstände').':';
            foreach ($lose as $i) {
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
                $zeilen[] = '- '.implode(' · ', $teile);
            }
        }

        return $this->antwort(implode("\n", $zeilen), [
            'raum' => ['id' => $raum->display_id, 'name' => $raum->name, 'beschreibung' => $raum->description],
            'boxen' => $boxen->map(fn (Box $b) => Darstellung::boxKurz($b, $b->items_count))->all(),
            'lose' => $lose->getCollection()->map(fn (Item $i) => [
                'id' => $i->display_id, 'name' => $i->name, 'marke' => $i->brand, 'modell' => $i->model,
                'kategorie' => $i->category?->name, 'fotos' => $i->images_count, 'zubehoer' => $i->child_items_count,
            ])->all(),
            'seite' => $lose->currentPage(),
            'seiten' => $lose->lastPage(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'raum' => $schema->string()->required()->description('Raum: R3, 3 oder eindeutiger Name'),
            'seite' => $schema->integer()->min(1)->description('Seite der losen Gegenstände (100 pro Seite), Standard 1'),
        ];
    }
}
