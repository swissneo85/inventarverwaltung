<?php

namespace App\Mcp\Tools;

use App\Actions\Items\MoveItem;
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

#[Name('zubehoer-zuordnen')]
#[Title('Zubehör zuordnen')]
#[Description('Macht einen Gegenstand zum Zubehör eines anderen (z. B. Akku zur Bohrmaschine). Das Zubehör liegt dann am Ort des Hauptgegenstands.')]
#[IsIdempotent]
#[IsOpenWorld(false)]
class ZubehoerZuordnen extends SchreibendesWerkzeug
{
    public function __construct(private MoveItem $move) {}

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $request->validate(['gegenstand' => 'required', 'gehoert_zu' => 'required']);
        $user = $this->benutzer($request);
        $item = IdResolver::itemOrFail($request->get('gegenstand'), $user);
        $haupt = IdResolver::itemOrFail($request->get('gehoert_zu'), $user);
        $vorher = $item->location_path ?: 'Inbox';

        $this->move->toItem($item, $haupt);

        return $this->gegenstandAntwort("Zugeordnet (vorher: {$vorher}):", $item, $user);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'gegenstand' => $schema->string()->required()->description('Das Zubehör: I42 oder 42'),
            'gehoert_zu' => $schema->string()->required()->description('Der Hauptgegenstand: I42 oder 42'),
        ];
    }
}
