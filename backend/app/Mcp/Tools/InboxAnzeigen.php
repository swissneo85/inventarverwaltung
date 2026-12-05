<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\Darstellung;
use App\Models\Box;
use App\Models\Item;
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

#[Name('inbox-anzeigen')]
#[Title('Inbox anzeigen')]
#[Description('Zeigt die Gegenstände in der Inbox (noch nicht einsortiert), neueste zuerst, mit Kennung, Name, Datum und Anzahl Fotos. Dazu die Boxen, die in der Inbox liegen.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class InboxAnzeigen extends InventarTool
{
    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $p = $request->validate([
            'seite' => 'nullable|integer|min:1',
            'pro_seite' => 'nullable|integer|min:1|max:100',
        ]);

        $items = Item::with('category')
            ->withCount('images')
            ->visibleToUser($this->benutzer($request))
            ->where('is_in_inbox', true)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($p['pro_seite'] ?? 10, ['*'], 'page', $p['seite'] ?? 1);

        $boxen = Box::withCount('items')->where('is_in_inbox', true)->ordered()->get();

        $zeilen = [];
        if ($items->total() === 0) {
            $zeilen[] = 'Keine Gegenstände in der Inbox.';
        } else {
            $zeilen[] = 'Gegenstände in der Inbox, '.$this->seitenhinweis($items->currentPage(), $items->lastPage(), $items->total(), 'Einträge').':';
            foreach ($items as $i) {
                $fotos = $i->images_count === 1 ? '1 Foto' : "{$i->images_count} Fotos";
                $markeModell = Darstellung::markeModell($i);
                $zeilen[] = "- {$i->display_id} {$i->name}".($markeModell ? " · {$markeModell}" : '')
                    ." · angelegt {$i->created_at?->format('d.m.Y H:i')} · {$fotos}";
            }
        }

        if ($boxen->isNotEmpty()) {
            $zeilen[] = 'Boxen in der Inbox:';
            foreach ($boxen as $b) {
                $zeilen[] = "- {$b->display_id} {$b->name} · {$b->items_count} Gegenstände";
            }
        }

        return $this->antwort(implode("\n", $zeilen), [
            'gegenstaende' => $items->getCollection()->map(fn (Item $i) => [
                'id' => $i->display_id,
                'name' => $i->name,
                'marke' => $i->brand,
                'modell' => $i->model,
                'angelegt' => $i->created_at?->format('Y-m-d H:i'),
                'fotos' => $i->images_count,
            ])->all(),
            'boxen' => $boxen->map(fn (Box $b) => ['id' => $b->display_id, 'name' => $b->name, 'gegenstaende' => $b->items_count])->all(),
            'seite' => $items->currentPage(),
            'seiten' => $items->lastPage(),
            'total' => $items->total(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'seite' => $schema->integer()->min(1)->description('Seite, Standard 1'),
            'pro_seite' => $schema->integer()->min(1)->max(100)->description('Einträge pro Seite, Standard 10'),
        ];
    }
}
