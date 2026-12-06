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
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('inbox-eintrag-erledigen')]
#[Title('Inbox-Eintrag erledigen')]
#[Description('Bearbeitet einen Gegenstand aus der Inbox und sortiert ihn in einem Schritt ein: Name und Felder setzen und genau einen Ort angeben (box, raum oder gehoert_zu). Danach liegt er nicht mehr in der Inbox. Vorher die Vorschläge mit dem Benutzer abstimmen.')]
#[IsOpenWorld(false)]
class InboxEintragErledigen extends SchreibendesWerkzeug
{
    public function __construct(private UpdateItem $update) {}

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $request->validate(['gegenstand' => 'required', 'name' => 'required|string|max:255']);
        $user = $this->benutzer($request);
        $item = IdResolver::itemOrFail($request->get('gegenstand'), $user);

        if (! $item->is_in_inbox) {
            throw new ActionException("{$item->display_id} {$item->name} liegt nicht in der Inbox. Benutze gegenstand-bearbeiten und die Verschiebe-Werkzeuge.", 422);
        }

        $standort = Gegenstandsfelder::standort($request, $user)
            ?? throw new ActionException('Bitte einen Ort angeben: box, raum oder gehoert_zu.', 422);

        $this->update->handle($item, Gegenstandsfelder::ausRequest($request, neu: false) + $standort);

        return $this->gegenstandAntwort('Einsortiert:', $item, $user);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'gegenstand' => $schema->string()->required()->description('Kennung des Inbox-Gegenstands: I42 oder 42'),
            'name' => $schema->string()->required()->description('Name des Gegenstands'),
        ] + Gegenstandsfelder::standortSchema($schema) + Gegenstandsfelder::schema($schema);
    }
}
