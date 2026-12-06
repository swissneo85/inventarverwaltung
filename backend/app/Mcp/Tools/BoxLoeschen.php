<?php

namespace App\Mcp\Tools;

use App\Actions\ActionException;
use App\Actions\Boxes\DeleteBox;
use App\Mcp\Support\Darstellung;
use App\Mcp\Support\Zielangabe;
use App\Models\Item;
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

#[Name('box-loeschen')]
#[Title('Box löschen')]
#[Description('Löscht eine Box. Eine leere Box wird einfach gelöscht. Hat sie Inhalt, muss inhalt_nach sagen, wohin er kommt (box:B3, raum:R5 oder inbox); ohne kommt eine Liste des Inhalts zurück. Nur nach ausdrücklicher Zustimmung des Benutzers; bestaetigung muss der Name der Box sein.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class BoxLoeschen extends AdminWerkzeug
{
    private const MAX_ZEILEN = 25;

    public function __construct(private DeleteBox $delete) {}

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $request->validate(['box' => 'required', 'bestaetigung' => 'required|string', 'inhalt_nach' => 'nullable|string']);
        $box = IdResolver::boxOrFail($request->get('box'));
        $this->pruefeBestaetigung($box->name, $request->get('bestaetigung'));

        $ziel = filled($request->get('inhalt_nach')) ? Zielangabe::inhaltNach($request->get('inhalt_nach')) : null;
        $inhalt = $box->items()->with(['category', 'box.room', 'room'])->withCount('images')->orderBy('name')->get();

        if ($inhalt->isNotEmpty() && ! $ziel) {
            $zeilen = $inhalt->take(self::MAX_ZEILEN)->map(fn (Item $i) => '- '.Darstellung::gegenstandZeile($i));
            $mehr = $inhalt->count() > self::MAX_ZEILEN ? "\n- … und ".($inhalt->count() - self::MAX_ZEILEN).' weitere' : '';
            throw new ActionException("Nicht gelöscht: {$box->display_id} {$box->name} enthält {$inhalt->count()} Gegenstände. Gib mit inhalt_nach an, wohin sie kommen (box:…, raum:… oder inbox).\n".$zeilen->implode("\n").$mehr, 422);
        }

        $bezeichnung = "{$box->display_id} {$box->name}";
        $anzahl = $this->delete->handle($box, $ziel);

        $text = "Gelöscht: {$bezeichnung}.";
        if ($anzahl > 0) {
            $text .= " {$anzahl} Gegenstände liegen jetzt hier: {$ziel->bezeichnung()}.";
        }

        return $this->antwort($text, ['geloescht' => $bezeichnung, 'verschoben' => $anzahl, 'ziel' => $ziel?->bezeichnung()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'box' => $schema->string()->required()->description('Box: B10, 10 oder eindeutiger Name'),
            'bestaetigung' => $schema->string()->required()->description('Der Name der Box, als Bestätigung'),
            'inhalt_nach' => $schema->string()->description('Wohin der Inhalt kommt: box:B3, raum:R5 oder inbox'),
        ];
    }
}
