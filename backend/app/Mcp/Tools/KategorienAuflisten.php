<?php

namespace App\Mcp\Tools;

use App\Models\Category;
use App\Models\Item;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('kategorien-auflisten')]
#[Title('Kategorien auflisten')]
#[Description('Listet die Kategorien als Baum (Haupt- und Unterkategorien) mit ID und Anzahl aktiver Gegenstände. Nur Kategorien, die der Benutzer sehen darf.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class KategorienAuflisten extends InventarTool
{
    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $user = $this->benutzer($request);

        $anzahl = Item::query()->visibleToUser($user)->where('status', 'aktiv')
            ->whereNotNull('category_id')
            ->selectRaw('category_id, count(*) as anzahl')->groupBy('category_id')
            ->pluck('anzahl', 'category_id');

        $kategorien = Category::where('active', true)->ordered()->get()
            ->filter(fn (Category $c) => $user->canViewCategory($c->id))
            ->values();

        if ($kategorien->isEmpty()) {
            return $this->antwort('Es gibt keine Kategorien.', ['kategorien' => []]);
        }

        // Wurzeln: ohne Oberkategorie oder deren Oberkategorie nicht sichtbar ist
        $ids = $kategorien->pluck('id')->all();
        $wurzeln = $kategorien->filter(fn (Category $c) => ! $c->parent_id || ! in_array($c->parent_id, $ids, true));

        $zeilen = [];
        $baum = [];
        foreach ($wurzeln as $c) {
            $baum[] = $this->knoten($c, $kategorien, $anzahl, 0, $zeilen);
        }

        return $this->antwort(implode("\n", $zeilen), ['kategorien' => $baum]);
    }

    private function knoten(Category $c, Collection $alle, Collection $anzahl, int $tiefe, array &$zeilen): array
    {
        $n = (int) ($anzahl[$c->id] ?? 0);
        $zeilen[] = str_repeat('  ', $tiefe)."- {$c->id} {$c->name} ({$n})";

        // foreach statt map: $zeilen wird per Referenz gefüllt
        $kinder = [];
        foreach ($alle->where('parent_id', $c->id) as $k) {
            $kinder[] = $this->knoten($k, $alle, $anzahl, $tiefe + 1, $zeilen);
        }

        return array_filter([
            'id' => $c->id,
            'name' => $c->name,
            'beschreibung' => $c->description,
            'gegenstaende' => $n,
            'unterkategorien' => $kinder ?: null,
        ], fn ($v) => $v !== null);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function protokollZusammenfassung(array $daten): ?string
    {
        $zaehlen = function (array $knoten) use (&$zaehlen): int {
            return array_sum(array_map(fn (array $k) => 1 + $zaehlen($k['unterkategorien'] ?? []), $knoten));
        };

        return isset($daten['kategorien']) ? $zaehlen($daten['kategorien']).' Kategorien' : null;
    }
}
