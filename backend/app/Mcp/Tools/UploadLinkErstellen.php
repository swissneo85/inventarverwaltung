<?php

namespace App\Mcp\Tools;

use App\Actions\UploadLinks\CreateUploadLink;
use App\Support\IdResolver;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('upload-link-erstellen')]
#[Title('Upload-Link erstellen')]
#[Description('Erzeugt einen Link, über den der Benutzer am Handy Fotos, Rechnungen oder Anleitungen zu einem Gegenstand hochlädt (Bilder aus dem Chat kann der Server nicht übernehmen). Der Link gilt 15 Minuten, mehrmals, für bis zu 10 Dateien, und funktioniert nur im Heimnetz oder über VPN. Gib ihn dem Benutzer weiter; danach zeigt fotos-anzeigen die neuen Fotos.')]
#[IsOpenWorld(false)]
class UploadLinkErstellen extends SchreibendesWerkzeug
{
    public function __construct(private CreateUploadLink $create) {}

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $request->validate(['gegenstand' => 'required']);
        $user = $this->benutzer($request);
        $item = IdResolver::itemOrFail($request->get('gegenstand'), $user);

        ['link' => $link, 'url' => $url] = $this->create->handle($item, $user);
        $bis = $link->expires_at->timezone('Europe/Zurich')->format('H:i');

        return $this->antwort(
            "Upload-Link für {$item->display_id} {$item->name}:\n{$url}\nGültig bis {$bis} Uhr, für bis zu {$link->max_files} Dateien (Fotos, Rechnung, Anleitung).",
            ['gegenstand' => $item->display_id, 'url' => $url, 'gueltig_bis' => $link->expires_at->toIso8601String(), 'max_dateien' => $link->max_files],
        );
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'gegenstand' => $schema->string()->required()->description('Kennung des Gegenstands: I42 oder 42'),
        ];
    }
}
