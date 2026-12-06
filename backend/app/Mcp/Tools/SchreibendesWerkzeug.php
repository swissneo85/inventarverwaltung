<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\Darstellung;
use App\Models\Item;
use App\Models\User;
use Laravel\Mcp\ResponseFactory;

/**
 * Werkzeuge, die Daten ändern: nur für editor und admin (wie die API-Routen
 * mit role:admin,editor). Für viewer sind sie nicht sichtbar.
 */
abstract class SchreibendesWerkzeug extends InventarTool
{
    protected function erlaubt(?User $user): bool
    {
        return (bool) $user?->canEdit();
    }

    protected function aendernd(): bool
    {
        return true;
    }

    /** «Gespeichert: I42 Bohrmaschine · …» plus alle Felder als structuredContent. */
    protected function gegenstandAntwort(string $einleitung, Item $item, User $user): ResponseFactory
    {
        $item->refresh()->load(['category', 'subcategory', 'person', 'loanedToPerson', 'room', 'box.room', 'parentItem'])
            ->loadCount('images');

        return $this->antwort(
            $einleitung."\n".Darstellung::gegenstandZeile($item),
            Darstellung::gegenstandVoll($item, $user),
        );
    }
}
