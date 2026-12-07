<?php

namespace App\Actions\Druck;

use App\Actions\ActionException;
use App\Models\Box;
use App\Models\Item;
use App\Models\Room;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Findet die Gegenstände, Boxen und Räume, für die Etiketten gedruckt werden sollen.
 * Gegenstände nur, wenn der Benutzer sie sehen darf (Kategorie-Rechte).
 *
 * Ein Ziel ist ['art' => item|box|room, 'ziel' => Model, 'override' => ?string].
 */
class EtikettZiele
{
    public const ARTEN = ['item', 'box', 'room'];

    public const PRAEFIX = ['I' => 'item', 'B' => 'box', 'R' => 'room'];

    /**
     * @param  list<array{art: string, id: int|string, override_text?: ?string}>  $eintraege
     * @return list<array{art: string, ziel: Model, override: ?string}>
     *
     * @throws ActionException 404, wenn ein Eintrag nicht (mehr) existiert
     */
    public function ausEintraegen(?User $user, array $eintraege): array
    {
        return array_map(function (array $e) use ($user) {
            $ziel = $this->laden($user, $e['art'], (int) $e['id'])
                ?? throw new ActionException(self::kennung($e['art'], (int) $e['id']).' nicht gefunden.', 404);

            return ['art' => $e['art'], 'ziel' => $ziel, 'override' => $e['override_text'] ?? null];
        }, $eintraege);
    }

    /**
     * Kennungen (I34, B12, R4, gemischt) auflösen. Unbekannte werden nicht übersprungen,
     * sondern als «fehlend» gemeldet.
     *
     * @param  list<string>  $kennungen
     * @return array{gefunden: list<array{art: string, ziel: Model, override: ?string}>, fehlend: list<string>}
     */
    public function ausKennungen(?User $user, array $kennungen): array
    {
        $gefunden = [];
        $fehlend = [];

        foreach ($kennungen as $roh) {
            $teil = self::zerlegen((string) $roh);
            $ziel = $teil ? $this->laden($user, $teil[0], $teil[1]) : null;

            if ($ziel) {
                $gefunden[] = ['art' => $teil[0], 'ziel' => $ziel, 'override' => null];
            } else {
                $fehlend[] = trim((string) $roh);
            }
        }

        return ['gefunden' => $gefunden, 'fehlend' => $fehlend];
    }

    /**
     * Vorschläge für eine unbekannte Kennung, höchstens 5:
     * - blosse Zahl «42»: die existierenden I42, B42, R42
     * - Text «Bohrmaschine»: Gegenstände, Boxen und Räume mit dem Text im Namen
     * - Kennung, die es nicht gibt («I9999»): nichts
     *
     * @return list<string> z. B. ["I42 Bohrmaschine", "B42 Werkzeug"]
     */
    public function vorschlaege(?User $user, string $roh): array
    {
        $roh = trim($roh);
        if ($roh === '' || self::zerlegen($roh)) {
            return [];
        }

        $treffer = [];
        if (ctype_digit($roh)) {
            foreach (self::ARTEN as $art) {
                if ($ziel = $this->laden($user, $art, (int) $roh)) {
                    $treffer[] = self::kennung($art, $ziel->id).' '.$ziel->name;
                }
            }

            return $treffer;
        }

        $muster = '%'.str_replace(['%', '_'], ['\%', '\_'], $roh).'%';
        $abfragen = [
            'item' => Item::query()->visibleToUser($user)->where('status', 'aktiv'),
            'box' => Box::query(),
            'room' => Room::query(),
        ];
        foreach ($abfragen as $art => $query) {
            foreach ($query->where('name', 'like', $muster)->orderBy('name')->limit(5)->get(['id', 'name']) as $ziel) {
                $treffer[] = self::kennung($art, $ziel->id).' '.$ziel->name;
            }
        }

        return array_slice($treffer, 0, 5);
    }

    /** «I34», «b 12», «R-4» → ['item', 34]. Blosse Zahlen sind mehrdeutig → null. */
    public static function zerlegen(string $kennung): ?array
    {
        if (! preg_match('/^\s*([IBR])\s*-?\s*(\d+)\s*$/i', $kennung, $m)) {
            return null;
        }

        return [self::PRAEFIX[strtoupper($m[1])], (int) $m[2]];
    }

    public static function kennung(string $art, int $id): string
    {
        return array_search($art, self::PRAEFIX, true).$id;
    }

    /** Ziel mit den Beziehungen, die das Etikett braucht. Unsichtbar = null. */
    public function laden(?User $user, string $art, int $id): ?Model
    {
        return match ($art) {
            'item' => Item::query()->visibleToUser($user)->with(['box.room', 'room', 'parentItem'])->find($id),
            'box' => Box::query()->with('room')->find($id),
            'room' => Room::query()->find($id),
            default => throw new ActionException("Unbekannte Art «{$art}». Erlaubt: item, box, room.", 422),
        };
    }
}
