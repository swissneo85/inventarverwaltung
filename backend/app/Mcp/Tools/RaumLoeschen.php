<?php

namespace App\Mcp\Tools;

use App\Actions\ActionException;
use App\Actions\Rooms\DeleteRoom;
use App\Mcp\Support\Zielangabe;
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

#[Name('raum-loeschen')]
#[Title('Raum löschen')]
#[Description('Löscht einen Raum. Ein leerer Raum wird einfach gelöscht. Hat er lose Gegenstände oder Boxen, muss inhalt_nach sagen, wohin sie kommen: raum:R5 (Boxen samt Inhalt ziehen in diesen Raum) oder inbox. Nur nach ausdrücklicher Zustimmung des Benutzers; bestaetigung muss der Name des Raums sein.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class RaumLoeschen extends AdminWerkzeug
{
    public function __construct(private DeleteRoom $delete) {}

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $request->validate(['raum' => 'required', 'bestaetigung' => 'required|string', 'inhalt_nach' => 'nullable|string']);
        $raum = IdResolver::roomOrFail($request->get('raum'));
        $this->pruefeBestaetigung($raum->name, $request->get('bestaetigung'));

        $ziel = filled($request->get('inhalt_nach')) ? Zielangabe::inhaltNach($request->get('inhalt_nach'), ['raum', 'inbox']) : null;
        $lose = $raum->items()->count();
        $boxen = $raum->boxes()->count();

        if (($lose > 0 || $boxen > 0) && ! $ziel) {
            throw new ActionException("Nicht gelöscht: R{$raum->id} {$raum->name} enthält {$lose} lose Gegenstände und {$boxen} Boxen. Gib mit inhalt_nach an, wohin sie kommen (raum:… oder inbox). Details: raum-anzeigen.", 422);
        }

        $bezeichnung = "R{$raum->id} {$raum->name}";
        $this->delete->handle($raum, $ziel?->raum, inInbox: (bool) $ziel?->istInbox());

        $text = "Gelöscht: {$bezeichnung}.";
        if ($lose > 0 || $boxen > 0) {
            $text .= " {$lose} lose Gegenstände und {$boxen} Boxen liegen jetzt hier: {$ziel->bezeichnung()}.";
        }

        return $this->antwort($text, [
            'geloescht' => $bezeichnung, 'gegenstaende_verschoben' => $lose, 'boxen_verschoben' => $boxen, 'ziel' => $ziel?->bezeichnung(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'raum' => $schema->string()->required()->description('Raum: R3, 3 oder eindeutiger Name'),
            'bestaetigung' => $schema->string()->required()->description('Der Name des Raums, als Bestätigung'),
            'inhalt_nach' => $schema->string()->description('Wohin lose Gegenstände und Boxen kommen: raum:R5 oder inbox'),
        ];
    }
}
