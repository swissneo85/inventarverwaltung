<?php

namespace App\Support;

use App\Models\Item;
use App\Models\User;
use Illuminate\Pagination\AbstractPaginator;
use Illuminate\Support\Collection;

/**
 * Aufbereitung von Gegenständen für die Ausgabe.
 */
class ItemPresenter
{
    /**
     * Entfernt den Kaufpreis aus Gegenständen, wenn der Benutzer ihn nicht sehen darf
     * (User::canViewKaufpreis()). Das Feld fehlt dann ganz, es ist nicht null.
     * Nimmt einen Gegenstand, eine Collection oder einen Paginator.
     */
    public static function hidePriceFor(?User $user, mixed $data): void
    {
        if ($user?->canViewKaufpreis()) {
            return;
        }

        if ($data instanceof AbstractPaginator) {
            $data->getCollection()->each->makeHidden('purchase_price');
        } elseif ($data instanceof Collection) {
            $data->each->makeHidden('purchase_price');
        } elseif ($data instanceof Item) {
            $data->makeHidden('purchase_price');
        }
    }
}
