<?php

namespace App\Mcp\Tools;

use App\Actions\ActionException;
use App\Models\Person;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('person-anlegen')]
#[Title('Person anlegen')]
#[Description('Legt eine neue Person an (für Besitzer und Ausleihe). Nur mit vollem Namen (Vor- und Nachname): Hat der Benutzer nur einen Vornamen genannt, frage zuerst nach dem vollen Namen. Prüfe vorher mit personen-auflisten, ob es die Person schon gibt.')]
#[IsOpenWorld(false)]
class PersonAnlegen extends SchreibendesWerkzeug
{
    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $daten = $request->validate(['name' => 'required|string|max:255']);
        $name = trim($daten['name']);

        if ($gleich = Person::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first()) {
            throw new ActionException("Person «{$gleich->name}» gibt es schon (ID {$gleich->id}).", 422);
        }

        $person = Person::create(['name' => $name, 'is_active' => true]);

        return $this->antwort("Angelegt: Person {$person->id} {$person->name}", ['id' => $person->id, 'name' => $person->name]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->required()->description('Voller Name, z. B. Paul Muster'),
        ];
    }
}
