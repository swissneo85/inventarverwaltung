<?php

namespace App\Mcp\Tools;

use App\Actions\ActionException;
use App\Models\Item;
use App\Models\ItemImage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('foto-loeschen')]
#[Title('Foto löschen')]
#[Description('Löscht ein Foto eines Gegenstands endgültig. Die Foto-IDs zeigt gegenstand-anzeigen. Nur nach ausdrücklicher Zustimmung des Benutzers.')]
#[IsDestructive]
#[IsOpenWorld(false)]
class FotoLoeschen extends AdminWerkzeug
{
    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $request->validate(['foto' => 'required|integer']);
        $foto = ItemImage::find($request->get('foto'));

        if (! $foto || $foto->imageable_type !== Item::class || ! ($item = Item::find($foto->imageable_id))) {
            throw new ActionException("Foto «{$request->get('foto')}» nicht gefunden. Die Foto-IDs zeigt gegenstand-anzeigen.", 404);
        }

        $foto->delete();
        $rest = $item->images()->count();

        return $this->antwort(
            "Gelöscht: Foto {$request->get('foto')} von {$item->display_id} {$item->name}. Noch {$rest} Fotos.",
            ['geloescht' => (int) $request->get('foto'), 'gegenstand' => $item->display_id, 'fotos_uebrig' => $rest],
        );
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'foto' => $schema->integer()->required()->description('Foto-ID aus gegenstand-anzeigen'),
        ];
    }
}
