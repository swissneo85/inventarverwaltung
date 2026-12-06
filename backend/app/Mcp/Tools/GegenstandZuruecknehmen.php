<?php

namespace App\Mcp\Tools;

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

#[Name('gegenstand-zuruecknehmen')]
#[Title('Ausgeliehenen Gegenstand zurücknehmen')]
#[Description('Vermerkt, dass ein ausgeliehener Gegenstand zurück ist.')]
#[IsIdempotent]
#[IsOpenWorld(false)]
class GegenstandZuruecknehmen extends SchreibendesWerkzeug
{
    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $request->validate(['gegenstand' => 'required']);
        $user = $this->benutzer($request);
        $item = IdResolver::itemOrFail($request->get('gegenstand'), $user);

        $bisher = $item->loanedToPerson;
        $item->update(['loaned_to_person_id' => null]);

        return $this->gegenstandAntwort(
            $bisher ? "Zurück von {$bisher->name}:" : 'War nicht ausgeliehen:',
            $item, $user,
        );
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'gegenstand' => $schema->string()->required()->description('Kennung des Gegenstands: I42 oder 42'),
        ];
    }
}
