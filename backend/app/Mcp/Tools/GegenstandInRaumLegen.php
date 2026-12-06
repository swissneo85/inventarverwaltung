<?php

namespace App\Mcp\Tools;

use App\Actions\ActionException;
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

#[Name('gegenstand-in-raum-legen')]
#[Title('Gegenstand lose in Raum legen')]
#[Description('Legt einen Gegenstand lose in einen Raum, z. B. «aus der Box nehmen». Ohne raum gilt der Raum der Box, in der er bisher liegt.')]
#[IsIdempotent]
#[IsOpenWorld(false)]
class GegenstandInRaumLegen extends SchreibendesWerkzeug
{
    public function __construct(private MoveItem $move) {}

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $request->validate(['gegenstand' => 'required']);
        $user = $this->benutzer($request);
        $item = IdResolver::itemOrFail($request->get('gegenstand'), $user);
        $vorher = $item->location_path ?: 'Inbox';

        $raum = filled($request->get('raum'))
            ? IdResolver::roomOrFail($request->get('raum'))
            : ($item->box?->room ?? throw new ActionException('Bitte einen Raum angeben: Der Gegenstand liegt in keiner Box mit Raum.', 422));

        $this->move->toRoom($item, $raum);

        return $this->gegenstandAntwort("Verschoben (vorher: {$vorher}):", $item, $user);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'gegenstand' => $schema->string()->required()->description('Kennung des Gegenstands: I42 oder 42'),
            'raum' => $schema->string()->description('Raum: R3, 3 oder eindeutiger Name. Ohne: Raum der bisherigen Box'),
        ];
    }
}
