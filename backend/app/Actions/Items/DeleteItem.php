<?php

namespace App\Actions\Items;

use App\Actions\ActionException;
use App\Models\Item;

class DeleteItem
{
    /**
     * Löscht einen Gegenstand samt Fotos und Dokumenten (Model-Ereignis, siehe DeletesMedia).
     *
     * Heutiges Verhalten: Hat er Zubehör, wird nicht gelöscht. Laut MCP-Plan (Entscheid 6)
     * soll das Zubehör künftig an seinen Ort wandern; das kommt mit Schritt 8.
     *
     * @throws ActionException 422, wenn der Gegenstand Zubehör hat
     */
    public function handle(Item $item): void
    {
        if ($item->childItems()->exists()) {
            throw new ActionException('Dieses Item kann nicht gelöscht werden, solange es Zubehör-Items enthält. Bitte zuerst die Zubehör-Items umhängen oder löschen.', 422);
        }

        $item->delete();
    }
}
