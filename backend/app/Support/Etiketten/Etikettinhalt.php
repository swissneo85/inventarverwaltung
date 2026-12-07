<?php

namespace App\Support\Etiketten;

use App\Models\Box;
use App\Models\Item;
use App\Models\Room;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Was auf ein Etikett kommt: die Kennung (= QR-Inhalt, nie eine URL, damit sich die
 * Adresse der App ändern darf) und die Zeilen für die Vorlage «qr_angaben».
 *
 *   Gegenstand: Name (oder Override), Marke/Modell, Ort
 *   Box:        Inhaltsvermerk (Standard: Boxname, Override möglich), Raum
 *   Raum:       Name (oder Override)
 */
final class Etikettinhalt
{
    /** @param  list<string>  $zeilen  ohne die Kennung, leere Zeilen sind schon entfernt */
    public function __construct(
        public readonly string $kennung,
        public readonly array $zeilen = [],
    ) {}

    public static function aus(Model $ziel, ?string $override = null): self
    {
        $override = self::sauber($override);

        return match (true) {
            $ziel instanceof Item => new self($ziel->display_id, self::ohneLeere([
                $override ?? $ziel->name,
                trim(($ziel->brand ?? '').' '.($ziel->model ?? '')),
                self::ortVon($ziel),
            ])),
            $ziel instanceof Box => new self($ziel->display_id, self::ohneLeere([
                $override ?? $ziel->name,
                $ziel->room ? "{$ziel->room->display_id} {$ziel->room->name}" : null,
            ])),
            $ziel instanceof Room => new self($ziel->display_id, self::ohneLeere([
                $override ?? $ziel->name,
            ])),
            default => throw new InvalidArgumentException('Unbekannte Etikett-Art: '.$ziel::class),
        };
    }

    /** Direkter Ort eines Gegenstands, kurz: «B10 Werkzeugkiste», «R3 Keller», «zu I42 Bohrmaschine». */
    private static function ortVon(Item $item): ?string
    {
        if ($item->is_in_inbox) {
            return null;
        }
        if ($item->box) {
            return "{$item->box->display_id} {$item->box->name}";
        }
        if ($item->room) {
            return "{$item->room->display_id} {$item->room->name}";
        }
        if ($item->parentItem) {
            return "zu {$item->parentItem->display_id} {$item->parentItem->name}";
        }

        return null;
    }

    private static function sauber(?string $text): ?string
    {
        $text = trim(preg_replace('/\s+/u', ' ', (string) $text));

        return $text === '' ? null : $text;
    }

    /** @return list<string> */
    private static function ohneLeere(array $zeilen): array
    {
        return array_values(array_filter(array_map(self::sauber(...), $zeilen), fn ($z) => $z !== null));
    }
}
