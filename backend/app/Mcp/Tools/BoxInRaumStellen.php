<?php

namespace App\Mcp\Tools;

use App\Actions\Boxes\MoveBox;
use App\Mcp\Support\Darstellung;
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

#[Name('box-in-raum-stellen')]
#[Title('Box in Raum stellen')]
#[Description('Stellt eine Box in einen Raum, auch eine Box aus der Inbox. Der Inhalt kommt mit.')]
#[IsIdempotent]
#[IsOpenWorld(false)]
class BoxInRaumStellen extends SchreibendesWerkzeug
{
    public function __construct(private MoveBox $move) {}

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $request->validate(['box' => 'required', 'raum' => 'required']);
        $box = IdResolver::boxOrFail($request->get('box'));
        $vorher = $box->is_in_inbox || ! $box->room ? 'Inbox' : "R{$box->room->id} {$box->room->name}";

        $this->move->toRoom($box, IdResolver::roomOrFail($request->get('raum')));
        $box->load('room');

        return $this->antwort("Verschoben (vorher: {$vorher}): ".Darstellung::boxZeile($box), Darstellung::boxKurz($box));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'box' => $schema->string()->required()->description('Box: B10, 10 oder eindeutiger Name'),
            'raum' => $schema->string()->required()->description('Raum: R3, 3 oder eindeutiger Name'),
        ];
    }
}
