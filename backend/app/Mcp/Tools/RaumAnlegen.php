<?php

namespace App\Mcp\Tools;

use App\Actions\ActionException;
use App\Models\Room;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('raum-anlegen')]
#[Title('Raum anlegen')]
#[Description('Legt einen neuen Raum an. Prüfe vorher mit raeume-auflisten, ob es ihn schon gibt.')]
#[IsOpenWorld(false)]
class RaumAnlegen extends SchreibendesWerkzeug
{
    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $p = $request->validate(['name' => 'required|string|max:255', 'beschreibung' => 'nullable|string']);
        $name = trim($p['name']);

        if ($gleich = Room::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first()) {
            throw new ActionException("Raum «{$gleich->name}» gibt es schon (R{$gleich->id}).", 422);
        }

        $raum = Room::create(['name' => $name, 'description' => $p['beschreibung'] ?? null]);

        return $this->antwort("Angelegt: R{$raum->id} {$raum->name}", ['id' => "R{$raum->id}", 'name' => $raum->name]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->required()->description('Name des Raums'),
            'beschreibung' => $schema->string(),
        ];
    }
}
