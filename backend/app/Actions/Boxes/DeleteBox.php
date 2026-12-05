<?php

namespace App\Actions\Boxes;

use App\Actions\ActionException;
use App\Models\Box;

class DeleteBox
{
    /**
     * Löscht eine leere Box. Gezählt werden alle Gegenstände, auch archivierte,
     * damit nichts ohne Ort zurückbleibt. Ziel für den Inhalt kommt mit Schritt 8.
     *
     * @throws ActionException 400, wenn die Box nicht leer ist
     */
    public function handle(Box $box): void
    {
        $count = $box->items()->count();
        if ($count > 0) {
            throw new ActionException("Box ist nicht leer – bitte zuerst Inhalt verschieben oder entfernen. ({$count} Items vorhanden)", 400);
        }

        $box->delete();
    }
}
