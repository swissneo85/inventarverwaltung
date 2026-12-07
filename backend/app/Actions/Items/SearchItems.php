<?php

namespace App\Actions\Items;

use App\Actions\ActionException;
use App\Models\Box;
use App\Models\Item;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Filter und Suche über Gegenstände. Gemeinsam für GET /api/items, /api/items/filter-counts
 * und die MCP-Werkzeuge.
 *
 * $filters hat dieselben Schlüssel wie die Query-Parameter der API. Ein Filter wirkt,
 * sobald sein Schlüssel vorhanden ist (wie $request->has()):
 *   status (Liste, «alle» = kein Filter; fehlt er: nur «aktiv»), room_id, box_id,
 *   category_ids | category_id, person_ids, search (Text oder I42/B10/R3),
 *   parent_item_id, in_inbox, no_category, no_photo, warranty_expiring, no_label (ohne Etikett),
 *   show_accessories,
 *   per_page, page (fehlt er, gilt ?page= der Anfrage).
 * Nur für die MCP-Werkzeuge (nicht über die API erreichbar): Parameter $roomIncludesContents
 * (Raum schliesst Gegenstände in seinen Boxen und deren Zubehör ein).
 */
class SearchItems
{
    public const RELATIONS = [
        'category', 'room', 'box.room', 'coverImage', 'person',
        'parentItem.room', 'parentItem.box.room',
        'parentItem.parentItem.room', 'parentItem.parentItem.box.room',
    ];

    /** Seitenweise Trefferliste mit allen Filtern. */
    public function paginate(?User $user, array $filters, bool $roomIncludesContents = false): LengthAwarePaginator
    {
        $query = $this->baseQuery($user, $filters, $isDisplayIdSearch, $roomIncludesContents)
            ->with(self::RELATIONS);

        if (array_key_exists('parent_item_id', $filters)) {
            $query->where('parent_item_id', $filters['parent_item_id']);
        }

        // Quick-Filter-Chips
        if (array_key_exists('in_inbox', $filters)) {
            $query->where('is_in_inbox', self::bool($filters['in_inbox']));
        }
        if (self::bool($filters['no_category'] ?? false)) {
            $query->whereNull('category_id');
        }
        if (self::bool($filters['no_photo'] ?? false)) {
            $query->whereDoesntHave('coverImage');
        }
        if (self::bool($filters['warranty_expiring'] ?? false)) {
            $query->warrantyExpiring(30);
        }
        if (self::bool($filters['no_label'] ?? false)) {
            $query->whereNull('etikett_gedruckt_am');
        }

        $this->hideAccessories($query, $filters, $isDisplayIdSearch, $roomIncludesContents);

        return $query->orderBy('name')->paginate(
            array_key_exists('per_page', $filters) ? $filters['per_page'] : 50,
            ['*'],
            'page',
            isset($filters['page']) ? (int) $filters['page'] : null,
        );
    }

    /**
     * Anzahl Treffer je Quick-Filter-Chip, ausgehend von den Basis-Filtern.
     * Die Chips selbst fliessen bewusst nicht ein, damit jeder unabhängig zählt.
     */
    public function counts(?User $user, array $filters): array
    {
        $query = $this->baseQuery($user, $filters, $isDisplayIdSearch);
        $this->hideAccessories($query, $filters, $isDisplayIdSearch);

        return [
            'inbox_count' => (clone $query)->where('is_in_inbox', true)->count(),
            'no_category_count' => (clone $query)->whereNull('category_id')->count(),
            'no_photo_count' => (clone $query)->whereDoesntHave('coverImage')->count(),
            'warranty_expiring_count' => (clone $query)->warrantyExpiring(30)->count(),
            'no_label_count' => (clone $query)->whereNull('etikett_gedruckt_am')->count(),
        ];
    }

    /**
     * Basis-Query: Kategorie-Rechte, Status, Raum, Box, Kategorie(n), Besitzer, Suche.
     *
     * @throws ActionException 422 bei unbekanntem Status
     */
    public function baseQuery(?User $user, array $filters, ?bool &$isDisplayIdSearch = null, bool $roomIncludesContents = false): Builder
    {
        $isDisplayIdSearch = false;
        $query = Item::query()->visibleToUser($user);

        // Status (Mehrfachauswahl). «alle» heisst: kein Filter.
        if (array_key_exists('status', $filters)) {
            $status = array_values(array_unique((array) $filters['status']));
            if (!in_array('alle', $status, true)) {
                if (array_diff($status, Item::STATUS_VALUES)) {
                    throw new ActionException('Ungültiger Status-Filter. Erlaubt: ' . implode(', ', Item::STATUS_VALUES), 422);
                }
                if ($status) {
                    $query->whereIn('status', $status);
                }
            }
        } else {
            $query->where('status', 'aktiv');
        }

        if (array_key_exists('room_id', $filters)) {
            if ($roomIncludesContents) {
                $query->whereIn('id', $this->idsInRoom((int) $filters['room_id']));
            } else {
                $query->where('room_id', $filters['room_id']);
            }
        }

        if (array_key_exists('box_id', $filters)) {
            $query->where('box_id', $filters['box_id']);
        }

        // category_ids[] hat Vorrang vor dem alten category_id
        if (array_key_exists('category_ids', $filters)) {
            $query->whereIn('category_id', (array) $filters['category_ids']);
        } elseif (array_key_exists('category_id', $filters)) {
            $query->where('category_id', $filters['category_id']);
        }

        if (array_key_exists('person_ids', $filters)) {
            $query->whereIn('person_id', (array) $filters['person_ids']);
        }

        // Suche: Anzeige-ID wird als Filter behandelt
        if (array_key_exists('search', $filters)) {
            $term = (string) $filters['search'];

            if (preg_match('/^([RBI])(\d+)$/i', $term, $m)) {
                $isDisplayIdSearch = true;
                $column = ['I' => 'id', 'B' => 'box_id', 'R' => 'room_id'][strtoupper($m[1])];
                $query->where($column, (int) $m[2]);
            } else {
                $query->search($term);
            }
        }

        return $query;
    }

    /** Zubehör ausblenden, ausser bei Anzeige-ID-Suche, show_accessories oder Raum mit Inhalt. */
    private function hideAccessories(Builder $query, array $filters, bool $isDisplayIdSearch, bool $roomIncludesContents = false): void
    {
        $roomWithContents = $roomIncludesContents && array_key_exists('room_id', $filters);
        if (!$isDisplayIdSearch && !$roomWithContents && !self::bool($filters['show_accessories'] ?? false)) {
            $query->topLevel();
        }
    }

    /**
     * IDs aller Gegenstände in einem Raum: lose im Raum, in seinen Boxen
     * und Zubehör davon (beliebig tief).
     */
    private function idsInRoom(int $roomId): array
    {
        $boxIds = Box::where('room_id', $roomId)->pluck('id');
        $ids = Item::where('room_id', $roomId)->orWhereIn('box_id', $boxIds)->pluck('id')->all();

        $level = $ids;
        while ($level) {
            $level = Item::whereIn('parent_item_id', $level)->whereNotIn('id', $ids)->pluck('id')->all();
            $ids = array_merge($ids, $level);
        }

        return $ids;
    }

    private static function bool(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
