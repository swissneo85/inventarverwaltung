<?php

namespace App\Actions\Boxes;

use App\Models\Box;

class CreateBox
{
    /** Legt eine Box an. Ohne Raum (und ohne is_in_inbox) landet sie in der Inbox. */
    public function handle(array $data): Box
    {
        $box = Box::create($data);

        if (empty($data['room_id']) && empty($data['is_in_inbox'])) {
            $box->is_in_inbox = true;
            $box->save();
        }

        return $box;
    }
}
