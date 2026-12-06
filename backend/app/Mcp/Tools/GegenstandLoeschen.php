<?php

namespace App\Mcp\Tools;

use App\Actions\Items\DeleteItem;
use App\Support\IdResolver;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('gegenstand-loeschen')]
#[Title('Gegenstand löschen')]
#[Description('Löscht einen Gegenstand endgültig, samt Fotos und Dokumenten. Zubehör wird nicht gelöscht, sondern an den Ort des Gegenstands verschoben. Nur nach ausdrücklicher Zustimmung des Benutzers; bestaetigung muss der Name des Gegenstands sein. Für «weggegeben» oder «entsorgt» besser gegenstaende-status-setzen.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class GegenstandLoeschen extends AdminWerkzeug
{
    public function __construct(private DeleteItem $delete) {}

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $request->validate(['gegenstand' => 'required', 'bestaetigung' => 'required|string']);
        $item = IdResolver::itemOrFail($request->get('gegenstand'), $this->benutzer($request));
        $this->pruefeBestaetigung($item->name, $request->get('bestaetigung'));

        $bezeichnung = "{$item->display_id} {$item->name}";
        $ort = $item->location_path ?: 'Inbox';
        $fotos = $item->images()->count();
        $dokumente = $item->documents()->count();

        $zubehoer = $this->delete->handle($item, zubehoerVerschieben: true);

        $text = "Gelöscht: {$bezeichnung} mit {$fotos} Fotos und {$dokumente} Dokumenten.";
        if ($zubehoer > 0) {
            $text .= "\n{$zubehoer} Zubehörteile liegen jetzt hier: {$ort}.";
        }

        return $this->antwort($text, [
            'geloescht' => $bezeichnung, 'fotos' => $fotos, 'dokumente' => $dokumente, 'zubehoer_verschoben' => $zubehoer,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'gegenstand' => $schema->string()->required()->description('Kennung des Gegenstands: I42 oder 42'),
            'bestaetigung' => $schema->string()->required()->description('Der Name des Gegenstands, als Bestätigung'),
        ];
    }
}
