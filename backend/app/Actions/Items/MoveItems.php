<?php

namespace App\Actions\Items;

use App\Actions\ActionException;
use App\Actions\Ziel;
use App\Models\Item;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Mehrere Gegenstände in einer Transaktion an ein Ziel verschieben: alles oder nichts.
 */
class MoveItems
{
    public const MAX = 50;

    public function __construct(private MoveItem $move) {}

    /**
     * @param  Collection<int, Item>  $items
     * @return list<array{item: Item, vorher: string}>
     *
     * @throws ActionException 422 bei mehr als MAX Gegenständen
     */
    public function handle(Collection $items, Ziel $ziel): array
    {
        if ($items->count() > self::MAX) {
            throw new ActionException('Höchstens '.self::MAX.' Gegenstände auf einmal.', 422);
        }

        return DB::transaction(fn () => $items->map(function (Item $item) use ($ziel) {
            $vorher = $item->location_path ?: 'Inbox';
            $this->move->toZiel($item, $ziel);

            return ['item' => $item, 'vorher' => $vorher];
        })->all());
    }
}
