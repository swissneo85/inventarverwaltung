<?php

namespace App\Actions\Boxes;

use App\Models\Box;
use App\Models\Room;

class MoveBox
{
    public function toRoom(Box $box, Room $room): Box
    {
        $box->room_id = $room->id;
        $box->is_in_inbox = false;
        $box->save();

        return $box;
    }

    public function toInbox(Box $box): Box
    {
        $box->room_id = null;
        $box->is_in_inbox = true;
        $box->save();

        return $box;
    }
}
