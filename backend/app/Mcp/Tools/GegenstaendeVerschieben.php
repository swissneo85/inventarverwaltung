<?php

namespace App\Mcp\Tools;

use App\Actions\Items\MoveItems;
use App\Mcp\Support\Zielangabe;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('gegenstaende-verschieben')]
#[Title('Mehrere Gegenstände verschieben')]
#[Description('Verschiebt bis zu 50 Gegenstände in einem Schritt an genau ein Ziel: box, raum (lose) oder inbox=true. Alles oder nichts: Ist eine Kennung falsch, wird nichts verschoben. Antwortet mit «vorher → nachher» pro Gegenstand. Vorher mit dem Benutzer abstimmen.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class GegenstaendeVerschieben extends SchreibendesWerkzeug
{
    public function __construct(private MoveItems $move) {}

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $request->validate(['gegenstaende' => 'required|array']);
        $items = Zielangabe::gegenstaende($request->get('gegenstaende'), $this->benutzer($request), MoveItems::MAX);
        $ziel = Zielangabe::ausRequest($request);

        $ergebnis = $this->move->handle($items, $ziel);

        $zeilen = ["{$items->count()} Gegenstände verschoben nach {$ziel->bezeichnung()}:"];
        $daten = [];
        foreach ($ergebnis as ['item' => $item, 'vorher' => $vorher]) {
            $zeilen[] = "- {$item->display_id} {$item->name}: {$vorher} → {$ziel->bezeichnung()}";
            $daten[] = ['id' => $item->display_id, 'name' => $item->name, 'vorher' => $vorher];
        }

        return $this->antwort(implode("\n", $zeilen), ['ziel' => $ziel->bezeichnung(), 'verschoben' => $daten]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'gegenstaende' => $schema->array()->items($schema->string())->required()->description('Kennungen, z. B. ["I12", "I13"], höchstens 50'),
            'box' => $schema->string()->description('In diese Box: B10, 10 oder eindeutiger Name'),
            'raum' => $schema->string()->description('Lose in diesen Raum: R3, 3 oder eindeutiger Name'),
            'inbox' => $schema->boolean()->description('true: zurück in die Inbox'),
        ];
    }
}
