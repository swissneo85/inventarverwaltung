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
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('gegenstand-verleihen')]
#[Title('Gegenstand verleihen')]
#[Description('Vermerkt, an wen ein Gegenstand ausgeliehen ist. person: ID oder eindeutiger Name aus personen-auflisten. Gibt es die Person nicht oder ist der Name nicht eindeutig, frage den Benutzer nach dem vollen Namen (Vor- und Nachname) und lege sie erst dann mit person-anlegen an.')]
#[IsOpenWorld(false)]
class GegenstandVerleihen extends SchreibendesWerkzeug
{
    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $request->validate(['gegenstand' => 'required', 'person' => 'required']);
        $user = $this->benutzer($request);
        $item = IdResolver::itemOrFail($request->get('gegenstand'), $user);
        $person = IdResolver::personOrFail($request->get('person'));

        $bisher = $item->loanedToPerson;
        $item->update(['loaned_to_person_id' => $person->id]);

        $einleitung = "Ausgeliehen an {$person->name}";
        if ($bisher && $bisher->id !== $person->id) {
            $einleitung .= " (bisher an {$bisher->name})";
        }

        return $this->gegenstandAntwort($einleitung.':', $item, $user);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'gegenstand' => $schema->string()->required()->description('Kennung des Gegenstands: I42 oder 42'),
            'person' => $schema->string()->required()->description('Person: ID oder eindeutiger Name'),
        ];
    }
}
