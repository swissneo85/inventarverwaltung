<?php

namespace App\Mcp\Tools;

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

#[Name('ausgeliehene-anzeigen')]
#[Title('Ausgeliehene Gegenstände anzeigen')]
#[Description('Listet ausgeliehene Gegenstände mit der Person, an die sie ausgeliehen sind. Optional nur für eine Person.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class AusgelieheneAnzeigen extends InventarTool
{
    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $request->validate(['person' => 'nullable']);
        $user = $this->benutzer($request);

        $query = Item::with(['loanedToPerson', 'category', 'room', 'box.room', 'parentItem'])
            ->withCount('images')
            ->visibleToUser($user)
            ->whereNotNull('loaned_to_person_id');

        $person = filled($request->get('person')) ? IdResolver::personOrFail($request->get('person')) : null;
        if ($person) {
            $query->where('loaned_to_person_id', $person->id);
        }

        $items = $query->orderBy('name')->get();

        if ($items->isEmpty()) {
            return $this->antwort(
                $person ? "An {$person->name} ist nichts ausgeliehen." : 'Es ist nichts ausgeliehen.',
                ['ausgeliehen' => []],
            );
        }

        $zeilen = $items->map(fn (Item $i) => Darstellung::gegenstandZeile($i).' · ausgeliehen an '.$i->loanedToPerson?->name);

        return $this->antwort(
            "{$items->count()} ausgeliehen:\n".$zeilen->implode("\n"),
            ['ausgeliehen' => $items->map(fn (Item $i) => Darstellung::gegenstandKurz($i) + ['ausgeliehen_an' => $i->loanedToPerson?->name])->all()],
        );
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'person' => $schema->string()->description('Person: ID oder eindeutiger Name (freiwillig)'),
        ];
    }
}
