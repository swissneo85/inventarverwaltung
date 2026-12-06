<?php

namespace App\Mcp\Tools;

use App\Actions\Items\SetItemStatus;
use App\Mcp\Support\Zielangabe;
use App\Models\Item;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('gegenstaende-status-setzen')]
#[Title('Status mehrerer Gegenstände setzen')]
#[Description('Setzt den Lebenszyklus von bis zu 50 Gegenständen, z. B. entsorgt, verkauft, verschenkt, verloren. Die Gegenstände bleiben erhalten, erscheinen in der Suche aber nur noch auf Wunsch. «aktiv» macht das rückgängig. Vorher mit dem Benutzer abstimmen.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class GegenstaendeStatusSetzen extends SchreibendesWerkzeug
{
    public function __construct(private SetItemStatus $setStatus) {}

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $p = $request->validate([
            'gegenstaende' => 'required|array',
            'status' => 'required|string',
            'datum' => 'nullable|date',
            'notiz' => 'nullable|string',
        ]);
        $items = Zielangabe::gegenstaende($p['gegenstaende'], $this->benutzer($request), SetItemStatus::MAX);

        $vorher = $items->mapWithKeys(fn (Item $i) => [$i->id => $i->status]);
        $this->setStatus->handle($items, $p['status'], $p['datum'] ?? null, $p['notiz'] ?? null);

        $zeilen = ["Status «{$p['status']}» gesetzt für {$items->count()} Gegenstände:"];
        foreach ($items as $item) {
            $zeilen[] = "- {$item->display_id} {$item->name} (vorher: {$vorher[$item->id]})";
        }

        return $this->antwort(implode("\n", $zeilen), [
            'status' => $p['status'],
            'gegenstaende' => $items->map(fn (Item $i) => ['id' => $i->display_id, 'vorher' => $vorher[$i->id]])->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'gegenstaende' => $schema->array()->items($schema->string())->required()->description('Kennungen, z. B. ["I12", "I13"], höchstens 50'),
            'status' => $schema->string()->enum(Item::STATUS_VALUES)->required()->description('Neuer Status'),
            'datum' => $schema->string()->description('Datum des Status JJJJ-MM-TT, Standard heute'),
            'notiz' => $schema->string()->description('z. B. «an Nachbar verkauft»'),
        ];
    }
}
