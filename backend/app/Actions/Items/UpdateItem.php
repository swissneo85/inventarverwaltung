<?php

namespace App\Actions\Items;

use App\Models\Item;
use App\Support\ItemRules;

class UpdateItem
{
    public function __construct(private MoveItem $move) {}

    /**
     * Ändert nur die übergebenen Felder. $data ist bereits mit ItemRules::update() geprüft.
     * Enthält $data ein Standortfeld, wird der Standort neu und eindeutig gesetzt.
     *
     * @throws \App\Actions\ActionException 422 bei Selbst- oder Zirkelbezug
     */
    public function handle(Item $item, array $data): Item
    {
        foreach (ItemRules::FOREIGN_KEYS as $field) {
            if (array_key_exists($field, $data) && $data[$field] === '') {
                $data[$field] = null;
            }
        }

        if (array_intersect_key($data, array_flip(ItemRules::LOCATION_FIELDS))) {
            if ($parentId = $data['parent_item_id'] ?? null) {
                $parent = $parentId == $item->id ? $item : Item::find($parentId);
                $this->move->assertValidParent(
                    $item,
                    $parent,
                    'Zirkelbezug erkannt: Das gewählte übergeordnete Item ist ein Unteritem dieses Items.'
                );
            }
            $data = MoveItem::exclusiveLocation($data);
        }

        $item->update($data);

        return $item;
    }
}
