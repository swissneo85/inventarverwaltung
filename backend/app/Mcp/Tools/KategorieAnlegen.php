<?php

namespace App\Mcp\Tools;

use App\Actions\ActionException;
use App\Models\Category;
use App\Support\IdResolver;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('kategorie-anlegen')]
#[Title('Kategorie anlegen')]
#[Description('Legt eine neue Kategorie an, optional als Unterkategorie. Prüfe vorher mit kategorien-auflisten, ob es eine passende schon gibt.')]
#[IsOpenWorld(false)]
class KategorieAnlegen extends SchreibendesWerkzeug
{
    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $p = $request->validate([
            'name' => 'required|string|max:255',
            'oberkategorie' => 'nullable',
            'beschreibung' => 'nullable|string',
        ]);
        $name = trim($p['name']);
        $ober = filled($p['oberkategorie'] ?? null) ? IdResolver::categoryOrFail($p['oberkategorie']) : null;

        $gleich = Category::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->where('parent_id', $ober?->id)->first();
        if ($gleich) {
            throw new ActionException("Kategorie «{$gleich->name}» gibt es dort schon (ID {$gleich->id}).", 422);
        }

        $kat = Category::create(['name' => $name, 'parent_id' => $ober?->id, 'description' => $p['beschreibung'] ?? null]);
        $pfad = ($ober ? "{$ober->name} › " : '').$kat->name;

        return $this->antwort("Angelegt: Kategorie {$kat->id} {$pfad}", [
            'id' => $kat->id, 'name' => $kat->name, 'oberkategorie' => $ober?->name,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->required()->description('Name der Kategorie'),
            'oberkategorie' => $schema->string()->description('Oberkategorie: ID oder eindeutiger Name. Ohne: Hauptkategorie'),
            'beschreibung' => $schema->string(),
        ];
    }
}
