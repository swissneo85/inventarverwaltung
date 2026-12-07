<?php

namespace App\Mcp\Support;

use App\Models\Box;
use App\Models\Item;
use App\Models\User;

/**
 * Kompakte Darstellung für die MCP-Werkzeuge: eine Zeile Text für Claude
 * und ein Array für structuredContent. Der Kaufpreis erscheint nur, wenn
 * der Benutzer ihn sehen darf (User::canViewKaufpreis()).
 */
class Darstellung
{
    /** Zeitzone für Zeiten in den Antworten (gespeichert wird UTC). */
    public const ZEITZONE = 'Europe/Zurich';

    /** «07.12.2026 20:25» in Schweizer Zeit; null bleibt null. */
    public static function zeit(?\DateTimeInterface $zeit, string $format = 'd.m.Y H:i'): ?string
    {
        return $zeit ? \Illuminate\Support\Carbon::instance($zeit)->timezone(self::ZEITZONE)->format($format) : null;
    }

    /**
     * «I42 Bohrmaschine · Bosch PSB 18 · Werkzeug · B3 Werkzeugkiste → R5 Keller · 2 Fotos»
     * Erwartet geladene Beziehungen category/box.room/room/parentItem (wie SearchItems::RELATIONS)
     * und images_count, sonst wird nachgeladen.
     */
    public static function gegenstandZeile(Item $item): string
    {
        $teile = [$item->display_id.' '.$item->name];

        if ($markeModell = self::markeModell($item)) {
            $teile[] = $markeModell;
        }
        if ($item->category) {
            $teile[] = $item->category->name;
        }
        $teile[] = $item->location_path ?: 'ohne Ort';

        $fotos = $item->images_count ?? $item->images()->count();
        if ($fotos > 0) {
            $teile[] = $fotos === 1 ? '1 Foto' : "{$fotos} Fotos";
        }
        if ($item->status !== 'aktiv') {
            $teile[] = "Status: {$item->status}";
        }

        return implode(' · ', $teile);
    }

    public static function gegenstandKurz(Item $item): array
    {
        return [
            'id' => $item->display_id,
            'name' => $item->name,
            'marke' => $item->brand,
            'modell' => $item->model,
            'kategorie' => $item->category?->name,
            'standort' => $item->location_path ?: null,
            'status' => $item->status,
            'fotos' => $item->images_count ?? $item->images()->count(),
        ];
    }

    /** Alle Felder eines Gegenstands (für gegenstand-anzeigen). */
    public static function gegenstandVoll(Item $item, ?User $user): array
    {
        $daten = [
            'id' => $item->display_id,
            'name' => $item->name,
            'beschreibung' => $item->description,
            'marke' => $item->brand,
            'modell' => $item->model,
            'seriennummer' => $item->serial_number,
            'artikelnummer' => $item->article_number,
            'ean' => $item->ean,
            'inventarnummer' => $item->inventory_number,
            'kategorie' => $item->category?->name,
            'unterkategorie' => $item->subcategory?->name,
            'besitzer' => $item->person?->name,
            'ausgeliehen_an' => $item->loanedToPerson?->name,
            'menge' => $item->quantity !== null ? (float) $item->quantity : null,
            'einheit' => $item->unit,
            'zustand' => $item->condition,
            'status' => $item->status,
            'status_datum' => $item->status_datum?->format('Y-m-d'),
            'status_notiz' => $item->status_notiz,
            'kaufdatum' => $item->purchased_at?->format('Y-m-d'),
            'garantie_bis' => $item->warranty_until?->format('Y-m-d'),
            'kaufpreis' => $item->purchase_price !== null ? (float) $item->purchase_price : null,
            'waehrung' => $item->currency,
            'haendler' => $item->dealer,
            'kaufort' => $item->purchase_location,
            'bestellnummer' => $item->order_number,
            'rechnung_vorhanden' => (bool) $item->invoice_present,
            'notizen' => $item->notes,
            'in_inbox' => (bool) $item->is_in_inbox,
            'standort' => $item->location_path ?: null,
            'angelegt' => $item->created_at?->format('Y-m-d H:i'),
            'geaendert' => $item->updated_at?->format('Y-m-d H:i'),
        ];

        if (! $user?->canViewKaufpreis()) {
            unset($daten['kaufpreis'], $daten['waehrung']);
        }

        return $daten;
    }

    public static function boxZeile(Box $box, ?int $anzahl = null): string
    {
        $ort = $box->is_in_inbox || ! $box->room ? 'Inbox' : "R{$box->room->id} {$box->room->name}";
        $zeile = "{$box->display_id} {$box->name} · {$ort}";
        if ($box->location_detail) {
            $zeile .= " ({$box->location_detail})";
        }
        if ($anzahl !== null) {
            $zeile .= " · {$anzahl} Gegenstände";
        }

        return $zeile;
    }

    public static function boxKurz(Box $box, ?int $anzahl = null): array
    {
        return array_filter([
            'id' => $box->display_id,
            'name' => $box->name,
            'typ' => $box->box_type,
            'raum' => $box->is_in_inbox || ! $box->room ? null : "R{$box->room->id} {$box->room->name}",
            'in_inbox' => (bool) $box->is_in_inbox,
            'ort_im_raum' => $box->location_detail,
            'gegenstaende' => $anzahl,
        ], fn ($v) => $v !== null);
    }

    public static function markeModell(Item $item): ?string
    {
        $text = trim(($item->brand ?? '').' '.($item->model ?? ''));

        return $text === '' ? null : $text;
    }

    public static function dateigroesse(?int $bytes): string
    {
        if (! $bytes) {
            return '?';
        }

        return $bytes >= 1048576
            ? number_format($bytes / 1048576, 1, '.', '').' MB'
            : max(1, (int) round($bytes / 1024)).' KB';
    }
}
