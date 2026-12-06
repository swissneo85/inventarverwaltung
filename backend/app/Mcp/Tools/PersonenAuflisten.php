<?php

namespace App\Mcp\Tools;

use App\Models\Person;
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

#[Name('personen-auflisten')]
#[Title('Personen auflisten')]
#[Description('Listet die aktiven Personen (Besitzer von Gegenständen und Personen, an die ausgeliehen wird) mit ID.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class PersonenAuflisten extends InventarTool
{
    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $personen = Person::where('is_active', true)->orderBy('name')->get();

        if ($personen->isEmpty()) {
            return $this->antwort('Es gibt keine aktiven Personen.', ['personen' => []]);
        }

        return $this->antwort(
            $personen->map(fn (Person $p) => "- {$p->id} {$p->name}")->implode("\n"),
            ['personen' => $personen->map(fn (Person $p) => ['id' => $p->id, 'name' => $p->name])->all()],
        );
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function protokollZusammenfassung(array $daten): ?string
    {
        return isset($daten['personen']) ? count($daten['personen']).' Personen' : null;
    }
}
