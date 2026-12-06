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

#[Name('gegenstand-in-box-legen')]
#[Title('Gegenstand in Box legen')]
#[Description('Legt einen Gegenstand in eine Box (auch aus der Inbox oder als Zubehör herausgelöst).')]
#[IsIdempotent]
#[IsOpenWorld(false)]
class GegenstandInBoxLegen extends SchreibendesWerkzeug
{
    public function __construct(private MoveItem $move) {}

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $request->validate(['gegenstand' => 'required', 'box' => 'required']);
        $user = $this->benutzer($request);
        $item = IdResolver::itemOrFail($request->get('gegenstand'), $user);
        $vorher = $item->location_path ?: 'Inbox';

        $this->move->toBox($item, IdResolver::boxOrFail($request->get('box')));

        return $this->gegenstandAntwort("Verschoben (vorher: {$vorher}):", $item, $user);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'gegenstand' => $schema->string()->required()->description('Kennung des Gegenstands: I42 oder 42'),
            'box' => $schema->string()->required()->description('Box: B10, 10 oder eindeutiger Name'),
        ];
    }
}
