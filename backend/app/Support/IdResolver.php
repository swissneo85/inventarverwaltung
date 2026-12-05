<?php

namespace App\Support;

use App\Models\Box;
use App\Models\Item;
use App\Models\Room;

/**
 * Findet Gegenstände, Boxen und Räume über die Zahl (42) oder die Anzeige-ID (I42, B10, R3).
 * Die Suche über Namen kommt mit den MCP-Werkzeugen dazu (Schritt 6).
 */
class IdResolver
{
    public static function item(int|string $ref): ?Item
    {
        return Item::findByDisplayId((string) $ref) ?? Item::find($ref);
    }

    public static function box(int|string $ref): ?Box
    {
        return Box::findByDisplayId((string) $ref) ?? Box::find($ref);
    }

    public static function room(int|string $ref): ?Room
    {
        return Room::findByDisplayId((string) $ref) ?? Room::find($ref);
    }
}
