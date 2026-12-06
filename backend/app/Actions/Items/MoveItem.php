<?php

namespace App\Actions\Items;

use App\Actions\ActionException;
use App\Actions\Ziel;
use App\Models\Box;
use App\Models\Item;
use App\Models\Room;

/**
 * Standort eines Gegenstands ändern: Raum, Box, Zubehör eines anderen Gegenstands oder Inbox.
 * Ein Gegenstand hat immer genau einen dieser Standorte.
 */
class MoveItem
{
    public const SELF_PARENT = 'Ein Item kann nicht sein eigenes übergeordnetes Item sein.';

    public function toRoom(Item $item, Room $room): Item
    {
        $item->assignToRoom($room);

        return $item;
    }

    public function toBox(Item $item, Box $box): Item
    {
        $item->assignToBox($box);

        return $item;
    }

    public function toInbox(Item $item): Item
    {
        $item->moveToInbox();

        return $item;
    }

    public function toZiel(Item $item, Ziel $ziel): Item
    {
        return match (true) {
            $ziel->box !== null => $this->toBox($item, $ziel->box),
            $ziel->raum !== null => $this->toRoom($item, $ziel->raum),
            default => $this->toInbox($item),
        };
    }

    /** Als Zubehör an $parent hängen. Verhindert Selbstbezug und Zirkel. */
    public function toItem(Item $item, Item $parent): Item
    {
        $this->assertValidParent($item, $parent, 'Zirkelbezug erkannt.');
        $item->assignToItem($parent);

        return $item;
    }

    /**
     * Prüft, ob $parent übergeordneter Gegenstand von $item sein darf.
     *
     * @throws ActionException 422
     */
    public function assertValidParent(Item $item, ?Item $parent, string $cycleMessage): void
    {
        if ($parent && $parent->id == $item->id) {
            throw new ActionException(self::SELF_PARENT, 422);
        }
        if ($parent && $parent->isDescendantOf($item->id)) {
            throw new ActionException($cycleMessage, 422);
        }
    }

    /**
     * Macht die Standortfelder in $data eindeutig. Vorrang: Zubehör, Raum, Box.
     * Ist nichts davon gesetzt, kommt der Gegenstand in die Inbox.
     */
    public static function exclusiveLocation(array $data): array
    {
        if ($data['parent_item_id'] ?? null) {
            return array_merge($data, ['room_id' => null, 'box_id' => null, 'is_in_inbox' => false]);
        }
        if ($data['room_id'] ?? null) {
            return array_merge($data, ['box_id' => null, 'parent_item_id' => null, 'is_in_inbox' => false]);
        }
        if ($data['box_id'] ?? null) {
            return array_merge($data, ['room_id' => null, 'parent_item_id' => null, 'is_in_inbox' => false]);
        }

        return array_merge($data, ['room_id' => null, 'box_id' => null, 'parent_item_id' => null, 'is_in_inbox' => true]);
    }
}
