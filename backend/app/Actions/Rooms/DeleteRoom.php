<?php

namespace App\Actions\Rooms;

use App\Actions\ActionException;
use App\Models\Room;

class DeleteRoom
{
    /**
     * Löscht einen leeren Raum (ohne lose Gegenstände und ohne Boxen).
     * Ziel für den Inhalt kommt mit Schritt 8.
     *
     * @throws ActionException 400, wenn der Raum nicht leer ist
     */
    public function handle(Room $room): void
    {
        $items = $room->items()->count();
        $boxes = $room->boxes()->count();
        if ($items > 0 || $boxes > 0) {
            throw new ActionException("Raum kann nicht gelöscht werden. Enthält {$items} Items und {$boxes} Boxen.", 400);
        }

        $room->delete();
    }
}
