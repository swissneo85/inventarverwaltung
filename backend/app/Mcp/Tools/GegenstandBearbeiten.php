<?php

namespace App\Mcp\Tools;

use App\Actions\ActionException;
use App\Actions\Items\UpdateItem;
use App\Mcp\Support\Gegenstandsfelder;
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

#[Name('gegenstand-bearbeiten')]
#[Title('Gegenstand bearbeiten')]
#[Description('Ändert nur die übergebenen Felder eines Gegenstands. Ein leerer String löscht ein Feld. Den Ort ändern die Werkzeuge gegenstand-in-box-legen, gegenstand-in-raum-legen und zubehoer-zuordnen.')]
#[IsIdempotent]
#[IsOpenWorld(false)]
class GegenstandBearbeiten extends SchreibendesWerkzeug
{
    public function __construct(private UpdateItem $update) {}

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $request->validate(['gegenstand' => 'required']);
        $user = $this->benutzer($request);
        $item = IdResolver::itemOrFail($request->get('gegenstand'), $user);

        $daten = Gegenstandsfelder::ausRequest($request, neu: false);
        if ($daten === []) {
            throw new ActionException('Keine Felder zum Ändern angegeben.', 422);
        }

        $this->update->handle($item, $daten);

        return $this->gegenstandAntwort('Gespeichert:', $item, $user);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'gegenstand' => $schema->string()->required()->description('Kennung des Gegenstands: I42 oder 42'),
            'name' => $schema->string()->description('Neuer Name'),
        ] + Gegenstandsfelder::schema($schema);
    }
}
