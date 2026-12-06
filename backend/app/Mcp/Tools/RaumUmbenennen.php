<?php

namespace App\Mcp\Tools;

use App\Actions\ActionException;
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

#[Name('raum-umbenennen')]
#[Title('Raum umbenennen oder beschreiben')]
#[Description('Ändert Name oder Beschreibung eines Raums. Nur übergebene Felder werden geändert, ein leerer String löscht die Beschreibung.')]
#[IsIdempotent]
#[IsOpenWorld(false)]
class RaumUmbenennen extends SchreibendesWerkzeug
{
    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $request->validate(['raum' => 'required', 'name' => 'sometimes|required|string|max:255', 'beschreibung' => 'nullable|string']);
        $raum = IdResolver::roomOrFail($request->get('raum'));

        $daten = [];
        if (array_key_exists('name', $request->all())) {
            $daten['name'] = trim($request->get('name'));
        }
        if (array_key_exists('beschreibung', $request->all())) {
            $daten['description'] = $request->get('beschreibung') === '' ? null : $request->get('beschreibung');
        }
        if ($daten === []) {
            throw new ActionException('Keine Felder zum Ändern angegeben.', 422);
        }

        $raum->update($daten);

        return $this->antwort("Gespeichert: R{$raum->id} {$raum->name}", [
            'id' => "R{$raum->id}", 'name' => $raum->name, 'beschreibung' => $raum->description,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'raum' => $schema->string()->required()->description('Raum: R3, 3 oder eindeutiger Name'),
            'name' => $schema->string()->description('Neuer Name'),
            'beschreibung' => $schema->string(),
        ];
    }
}
