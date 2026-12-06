<?php

namespace App\Actions\Items;

use App\Actions\ActionException;
use App\Models\Item;
use Illuminate\Support\Facades\DB;

class DeleteItem
{
    /**
     * Löscht einen Gegenstand samt Fotos und Dokumenten (Model-Ereignis, siehe DeletesMedia).
     *
     * Zubehör: Ohne $zubehoerVerschieben wird nicht gelöscht, solange es Zubehör gibt
     * (Verhalten der API). Mit $zubehoerVerschieben wandert das Zubehör an den Ort des
     * Gegenstands (Entscheid 6, MCP-Werkzeug gegenstand-loeschen).
     *
     * @return int Anzahl verschobener Zubehörteile
     *
     * @throws ActionException 422, wenn der Gegenstand Zubehör hat und es nicht verschoben werden soll
     */
    public function handle(Item $item, bool $zubehoerVerschieben = false): int
    {
        $zubehoer = $item->childItems()->get();

        if ($zubehoer->isNotEmpty() && ! $zubehoerVerschieben) {
            throw new ActionException('Dieses Item kann nicht gelöscht werden, solange es Zubehör-Items enthält. Bitte zuerst die Zubehör-Items umhängen oder löschen.', 422);
        }

        DB::transaction(function () use ($item, $zubehoer) {
            $ort = MoveItem::exclusiveLocation([
                'parent_item_id' => $item->parent_item_id,
                'room_id' => $item->room_id,
                'box_id' => $item->box_id,
            ]);
            foreach ($zubehoer as $teil) {
                $teil->update($ort);
            }

            $item->delete();
        });

        return $zubehoer->count();
    }
}
