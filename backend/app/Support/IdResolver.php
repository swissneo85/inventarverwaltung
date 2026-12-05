<?php

namespace App\Support;

use App\Actions\ActionException;
use App\Models\Box;
use App\Models\Category;
use App\Models\Item;
use App\Models\Person;
use App\Models\Room;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Findet Gegenstände, Boxen und Räume über die Zahl (42) oder die Anzeige-ID (I42, B10, R3).
 *
 * Die ...OrFail-Methoden (für die MCP-Werkzeuge) nehmen bei Boxen, Räumen, Kategorien
 * und Personen zusätzlich den Namen, wenn er eindeutig ist. Sonst werfen sie eine
 * ActionException mit den Kandidaten (422) bzw. «nicht gefunden» (404).
 */
class IdResolver
{
    /** So viele Kandidaten nennt die Fehlermeldung bei mehrdeutigen Namen höchstens. */
    private const MAX_KANDIDATEN = 10;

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

    /**
     * Gegenstand über I42 oder 42, nur wenn der Benutzer ihn sehen darf (Kategorie-Rechte).
     * Unsichtbare Gegenstände gelten als nicht gefunden.
     */
    public static function itemOrFail(int|string $ref, ?User $user): Item
    {
        $item = self::isId($ref) ? self::item(trim((string) $ref)) : null;

        if (! $item || ($user && ! $user->canViewCategory($item->category_id))) {
            throw new ActionException("Gegenstand «{$ref}» nicht gefunden. Gegenstände werden über die Kennung angegeben (I42 oder 42); suche sie mit gegenstaende-suchen.", 404);
        }

        return $item;
    }

    public static function boxOrFail(int|string $ref): Box
    {
        return self::byIdOrName(
            $ref, 'B', fn ($id) => Box::find($id), Box::query()->with('room'), 'Box',
            fn (Box $b) => "B{$b->id} {$b->name}".($b->room ? " (R{$b->room->id} {$b->room->name})" : ' (Inbox)'),
        );
    }

    public static function roomOrFail(int|string $ref): Room
    {
        return self::byIdOrName(
            $ref, 'R', fn ($id) => Room::find($id), Room::query(), 'Raum',
            fn (Room $r) => "R{$r->id} {$r->name}",
        );
    }

    public static function categoryOrFail(int|string $ref): Category
    {
        return self::byIdOrName(
            $ref, null, fn ($id) => Category::find($id), Category::query()->with('parent'), 'Kategorie',
            fn (Category $c) => "{$c->id} ".($c->parent ? "{$c->parent->name} › " : '').$c->name,
        );
    }

    public static function personOrFail(int|string $ref): Person
    {
        return self::byIdOrName(
            $ref, null, fn ($id) => Person::find($id), Person::query(), 'Person',
            fn (Person $p) => "{$p->id} {$p->name}",
        );
    }

    /**
     * Zahl oder Präfix+Zahl (B10) → Datensatz. Sonst Name: zuerst genau (ohne Gross/klein),
     * dann als Teil des Namens. Eindeutig → Datensatz, mehrdeutig → Fehler mit Kandidaten.
     *
     * @template T of Model
     * @param  callable(int): (T|null)  $find
     * @param  Builder<T>  $query
     * @param  callable(T): string  $label
     * @return T
     */
    private static function byIdOrName(int|string $ref, ?string $prefix, callable $find, Builder $query, string $art, callable $label): Model
    {
        $ref = trim((string) $ref);
        $pattern = $prefix ? '/^'.$prefix.'?(\d+)$/i' : '/^(\d+)$/';

        if (preg_match($pattern, $ref, $m)) {
            return $find((int) $m[1])
                ?? throw new ActionException("{$art} «{$ref}» nicht gefunden.", 404);
        }

        if ($ref === '') {
            throw new ActionException("{$art}: Bitte eine Kennung oder einen Namen angeben.", 422);
        }

        $exakt = (clone $query)->whereRaw('LOWER(name) = ?', [mb_strtolower($ref)])->get();
        $treffer = $exakt->isNotEmpty()
            ? $exakt
            : (clone $query)->where('name', 'like', '%'.$ref.'%')->orderBy('name')
                ->limit(self::MAX_KANDIDATEN + 1)->get();

        if ($treffer->count() === 1) {
            return $treffer->first();
        }

        if ($treffer->isEmpty()) {
            throw new ActionException("{$art} «{$ref}» nicht gefunden.", 404);
        }

        throw new ActionException(self::mehrdeutig($art, $ref, $treffer, $label), 422);
    }

    private static function mehrdeutig(string $art, string $ref, Collection $treffer, callable $label): string
    {
        $liste = $treffer->take(self::MAX_KANDIDATEN)->map($label)->implode("\n- ");
        $mehr = $treffer->count() > self::MAX_KANDIDATEN ? "\n- …" : '';

        return "{$art} «{$ref}» ist nicht eindeutig. Kandidaten:\n- {$liste}{$mehr}\nBitte die Kennung angeben.";
    }

    private static function isId(int|string $ref): bool
    {
        return (bool) preg_match('/^I?\d+$/i', trim((string) $ref));
    }
}
