<?php

namespace App\Mcp\Tools;

use App\Actions\Items\CreateItem;
use App\Mcp\Support\Gegenstandsfelder;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('gegenstand-anlegen')]
#[Title('Gegenstand anlegen')]
#[Description('Legt einen neuen Gegenstand an. Ort: box, raum oder gehoert_zu (Zubehör), höchstens einer; ohne Ort landet er in der Inbox. Alle Felder ausser name sind freiwillig.')]
#[IsOpenWorld(false)]
class GegenstandAnlegen extends SchreibendesWerkzeug
{
    public function __construct(private CreateItem $create) {}

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $user = $this->benutzer($request);
        $daten = Gegenstandsfelder::ausRequest($request, neu: true);
        $daten += Gegenstandsfelder::standort($request, $user) ?? [];

        $item = $this->create->handle($daten);

        return $this->gegenstandAntwort('Angelegt:', $item, $user);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['name' => $schema->string()->required()->description('Name des Gegenstands')]
            + Gegenstandsfelder::standortSchema($schema)
            + Gegenstandsfelder::schema($schema);
    }
}
