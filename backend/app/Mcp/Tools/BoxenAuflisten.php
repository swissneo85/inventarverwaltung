<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\Darstellung;
use App\Models\Box;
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

#[Name('boxen-auflisten')]
#[Title('Boxen auflisten')]
#[Description('Listet Boxen mit Raum, Ort im Raum und Anzahl aktiver Gegenstände darin. Optional nach Raum oder Text im Namen/Beschreibung filtern, ohne_etikett=true: nur Boxen ohne gedrucktes Etikett.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class BoxenAuflisten extends InventarTool
{
    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $p = $request->validate(['raum' => 'nullable', 'text' => 'nullable|string|max:200', 'ohne_etikett' => 'nullable|boolean']);
        $user = $this->benutzer($request);

        $query = Box::with('room')
            ->withCount(['items' => fn ($q) => $q->visibleToUser($user)->where('status', 'aktiv')]);

        $raum = filled($p['raum'] ?? null) ? IdResolver::roomOrFail($p['raum']) : null;
        if ($raum) {
            $query->where('room_id', $raum->id)->where('is_in_inbox', false);
        }
        if (filled($p['text'] ?? null)) {
            $text = '%'.trim($p['text']).'%';
            $query->where(fn ($q) => $q->where('name', 'like', $text)->orWhere('description', 'like', $text));
        }

        if ($p['ohne_etikett'] ?? false) {
            $query->whereNull('etikett_gedruckt_am');
        }

        $boxen = $query->ordered()->get();

        if ($boxen->isEmpty()) {
            return $this->antwort('Keine Boxen gefunden.', ['boxen' => []]);
        }

        return $this->antwort(
            "{$boxen->count()} Boxen:\n".$boxen->map(fn (Box $b) => Darstellung::boxZeile($b, $b->items_count))->implode("\n"),
            ['boxen' => $boxen->map(fn (Box $b) => Darstellung::boxKurz($b, $b->items_count))->all()],
        );
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'raum' => $schema->string()->description('Raum: R3, 3 oder eindeutiger Name'),
            'text' => $schema->string()->description('Teil des Namens oder der Beschreibung'),
            'ohne_etikett' => $schema->boolean()->description('nur Boxen, für die noch nie ein Etikett gedruckt wurde'),
        ];
    }
}
