<?php

namespace App\Actions\Rooms;

use App\Actions\ActionException;
use App\Actions\Boxes\MoveBox;
use App\Actions\Items\MoveItem;
use App\Models\Box;
use App\Models\Item;
use App\Models\Room;
use Illuminate\Support\Facades\DB;

class DeleteRoom
{
    public function __construct(private MoveItem $moveItem, private MoveBox $moveBox) {}

    /**
     * Löscht einen Raum.
     *
     * Ohne Ziel muss er leer sein (keine losen Gegenstände, keine Boxen; Verhalten der API).
     * Mit $raumNach ziehen lose Gegenstände und Boxen (samt Inhalt) in diesen Raum,
     * mit $inInbox beides in die Inbox. Alles in einer Transaktion.
     *
     * @return array{gegenstaende: int, boxen: int} verschoben
     *
     * @throws ActionException 400 nicht leer ohne Ziel, 422 Ziel ist der Raum selbst
     */
    public function handle(Room $room, ?Room $raumNach = null, bool $inInbox = false): array
    {
        $items = $room->items()->count();
        $boxes = $room->boxes()->count();
        if (($items > 0 || $boxes > 0) && ! $raumNach && ! $inInbox) {
            throw new ActionException("Raum kann nicht gelöscht werden. Enthält {$items} Items und {$boxes} Boxen.", 400);
        }
        if ($raumNach?->id === $room->id) {
            throw new ActionException('Der Inhalt kann nicht in den Raum verschoben werden, der gelöscht wird.', 422);
        }

        DB::transaction(function () use ($room, $raumNach) {
            foreach ($room->items()->get() as $item) {
                /** @var Item $item */
                $raumNach ? $this->moveItem->toRoom($item, $raumNach) : $this->moveItem->toInbox($item);
            }
            foreach ($room->boxes()->get() as $box) {
                /** @var Box $box */
                $raumNach ? $this->moveBox->toRoom($box, $raumNach) : $this->moveBox->toInbox($box);
            }
            $room->delete();
        });

        return ['gegenstaende' => $items, 'boxen' => $boxes];
    }
}
