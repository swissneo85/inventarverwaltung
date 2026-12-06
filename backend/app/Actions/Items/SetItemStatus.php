<?php

namespace App\Actions\Items;

use App\Actions\ActionException;
use App\Models\Item;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lebenszyklus mehrerer Gegenstände setzen (entsorgt, verkauft, …), in einer Transaktion.
 * Der Ort bleibt; nicht aktive Gegenstände erscheinen in der Suche nur auf Wunsch.
 */
class SetItemStatus
{
    public const MAX = 50;

    /**
     * @param  Collection<int, Item>  $items
     *
     * @throws ActionException 422 unbekannter Status oder zu viele Gegenstände
     */
    public function handle(Collection $items, string $status, ?string $datum = null, ?string $notiz = null): void
    {
        if (! in_array($status, Item::STATUS_VALUES, true)) {
            throw new ActionException('Ungültiger Status. Erlaubt: '.implode(', ', Item::STATUS_VALUES).'.', 422);
        }
        if ($items->count() > self::MAX) {
            throw new ActionException('Höchstens '.self::MAX.' Gegenstände auf einmal.', 422);
        }

        $daten = $status === 'aktiv'
            ? ['status' => 'aktiv', 'status_datum' => null, 'status_notiz' => null]
            : ['status' => $status, 'status_datum' => $datum ?? now()->toDateString(), 'status_notiz' => $notiz];

        DB::transaction(fn () => $items->each(fn (Item $item) => $item->update($daten)));
    }
}
