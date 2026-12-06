<?php

namespace App\Actions;

use App\Models\Box;
use App\Models\Room;

/**
 * Wohin Gegenstände (oder der Inhalt einer gelöschten Box bzw. eines Raums) kommen:
 * in eine Box, lose in einen Raum oder in die Inbox.
 */
final class Ziel
{
    private function __construct(public readonly ?Box $box, public readonly ?Room $raum) {}

    public static function box(Box $box): self
    {
        return new self($box, null);
    }

    public static function raum(Room $raum): self
    {
        return new self(null, $raum);
    }

    public static function inbox(): self
    {
        return new self(null, null);
    }

    public function istInbox(): bool
    {
        return ! $this->box && ! $this->raum;
    }

    /** «B3 Werkzeugkiste», «R5 Keller» oder «Inbox» */
    public function bezeichnung(): string
    {
        return match (true) {
            $this->box !== null => "B{$this->box->id} {$this->box->name}",
            $this->raum !== null => "R{$this->raum->id} {$this->raum->name}",
            default => 'Inbox',
        };
    }
}
