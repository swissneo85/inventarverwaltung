<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\Darstellung;
use App\Models\ItemDocument;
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
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('dokumente-anzeigen')]
#[Title('Dokumente anzeigen')]
#[Description('Listet die Dokumente eines Gegenstands (Quittung, Anleitung, Garantieschein …) mit Typ, Name und Grösse. Die Inhalte werden nicht zurückgegeben.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class DokumenteAnzeigen extends InventarTool
{
    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $request->validate(['gegenstand' => 'required']);
        $item = IdResolver::itemOrFail($request->get('gegenstand'), $this->benutzer($request));

        $dokumente = $item->documents()->orderBy('created_at')->get()->map(fn (ItemDocument $d) => [
            'dokument_id' => $d->id,
            'typ' => ItemDocument::TYPES[$d->type] ?? $d->type,
            'name' => $d->name,
            'groesse' => Darstellung::dateigroesse($d->file_size),
            'hochgeladen' => $d->created_at?->format('Y-m-d'),
        ]);

        if ($dokumente->isEmpty()) {
            return $this->antwort("{$item->display_id} {$item->name} hat keine Dokumente.", ['gegenstand' => $item->display_id, 'dokumente' => []]);
        }

        $zeilen = $dokumente->map(fn ($d) => "- {$d['typ']}: {$d['name']} ({$d['groesse']}, {$d['hochgeladen']})");

        return $this->antwort(
            "Dokumente zu {$item->display_id} {$item->name}:\n".$zeilen->implode("\n"),
            ['gegenstand' => $item->display_id, 'dokumente' => $dokumente->all()],
        );
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'gegenstand' => $schema->string()->required()->description('Kennung des Gegenstands: I42 oder 42'),
        ];
    }
}
