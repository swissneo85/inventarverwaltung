<?php

namespace App\Actions\Items;

use App\Models\Item;

class CreateItem
{
    /**
     * Legt einen Gegenstand an. $data ist bereits mit ItemRules::create() geprüft.
     * Ohne Raum, Box oder übergeordneten Gegenstand landet er in der Inbox.
     */
    public function handle(array $data): Item
    {
        return Item::create(MoveItem::exclusiveLocation($data));
    }
}
