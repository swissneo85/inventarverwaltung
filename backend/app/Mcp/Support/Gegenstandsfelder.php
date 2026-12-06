<?php

namespace App\Mcp\Support;

use App\Actions\ActionException;
use App\Models\User;
use App\Support\IdResolver;
use App\Support\ItemRules;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;

/**
 * Deutsche Parameter der MCP-Werkzeuge ↔ Spalten von items.
 * Validiert wird mit denselben Regeln wie die API (ItemRules), nur unter den deutschen Namen,
 * damit Fehlermeldungen die Parameter nennen, die Claude kennt.
 */
class Gegenstandsfelder
{
    /** Einfache Felder: Parameter → Spalte */
    public const FELDER = [
        'name' => 'name',
        'beschreibung' => 'description',
        'marke' => 'brand',
        'modell' => 'model',
        'seriennummer' => 'serial_number',
        'artikelnummer' => 'article_number',
        'ean' => 'ean',
        'inventarnummer' => 'inventory_number',
        'kaufpreis' => 'purchase_price',
        'waehrung' => 'currency',
        'kaufdatum' => 'purchased_at',
        'garantie_bis' => 'warranty_until',
        'haendler' => 'dealer',
        'kaufort' => 'purchase_location',
        'bestellnummer' => 'order_number',
        'rechnung_vorhanden' => 'invoice_present',
        'zustand' => 'condition',
        'menge' => 'quantity',
        'einheit' => 'unit',
        'notizen' => 'notes',
    ];

    /** Verweise über Kennung oder Namen: Parameter → Spalte */
    public const VERWEISE = [
        'kategorie' => 'category_id',
        'besitzer' => 'person_id',
    ];

    /**
     * Liest die übergebenen Felder aus dem Request und gibt sie als Spalten zurück.
     * Nur übergebene Felder erscheinen im Ergebnis. Ein leerer String löscht ein Feld
     * (ausser name).
     *
     * @throws \Illuminate\Validation\ValidationException
     * @throws ActionException Kategorie/Person nicht gefunden oder mehrdeutig
     */
    public static function ausRequest(Request $request, bool $neu): array
    {
        $eingabe = array_intersect_key($request->all(), self::FELDER + self::VERWEISE);

        foreach ($eingabe as $feld => $wert) {
            if ($wert === '' && $feld !== 'name') {
                $eingabe[$feld] = null;
            }
        }

        $regeln = $neu ? ItemRules::create() : ItemRules::update();
        $deutscheRegeln = [];
        foreach (self::FELDER as $param => $spalte) {
            $deutscheRegeln[$param] = $regeln[$spalte];
        }
        foreach (array_keys(self::VERWEISE) as $param) {
            $deutscheRegeln[$param] = 'nullable';
        }
        Validator::validate($eingabe, $deutscheRegeln);

        $daten = [];
        foreach ($eingabe as $param => $wert) {
            if (isset(self::FELDER[$param])) {
                $daten[self::FELDER[$param]] = $wert;
            }
        }
        // Spalten ohne NULL: Leeren setzt den Standardwert der Tabelle.
        if (array_key_exists('currency', $daten)) {
            $daten['currency'] = $daten['currency'] === null ? 'CHF' : strtoupper($daten['currency']);
        }
        if (array_key_exists('quantity', $daten) && $daten['quantity'] === null) {
            $daten['quantity'] = 1;
        }
        if (array_key_exists('invoice_present', $daten) && $daten['invoice_present'] === null) {
            $daten['invoice_present'] = false;
        }
        if (array_key_exists('kategorie', $eingabe)) {
            $daten['category_id'] = $eingabe['kategorie'] === null ? null : IdResolver::categoryOrFail($eingabe['kategorie'])->id;
        }
        if (array_key_exists('besitzer', $eingabe)) {
            $daten['person_id'] = $eingabe['besitzer'] === null ? null : IdResolver::personOrFail($eingabe['besitzer'])->id;
        }

        return $daten;
    }

    /**
     * Standort aus box | raum | gehoert_zu (höchstens einer). Gibt die Standortspalten
     * zurück oder null, wenn keiner angegeben ist.
     *
     * @throws ActionException mehr als ein Ziel, Ziel nicht gefunden
     */
    public static function standort(Request $request, ?User $user): ?array
    {
        $ziele = array_filter(
            ['box' => $request->get('box'), 'raum' => $request->get('raum'), 'gehoert_zu' => $request->get('gehoert_zu')],
            fn ($v) => $v !== null && $v !== '',
        );

        if (count($ziele) > 1) {
            throw new ActionException('Bitte nur einen Ort angeben: box, raum oder gehoert_zu.', 422);
        }

        return match (array_key_first($ziele)) {
            'box' => ['box_id' => IdResolver::boxOrFail($ziele['box'])->id],
            'raum' => ['room_id' => IdResolver::roomOrFail($ziele['raum'])->id],
            'gehoert_zu' => ['parent_item_id' => IdResolver::itemOrFail($ziele['gehoert_zu'], $user)->id],
            default => null,
        };
    }

    /** JSON-Schema für die drei Standort-Parameter. */
    public static function standortSchema(JsonSchema $schema): array
    {
        return [
            'box' => $schema->string()->description('In diese Box legen: B10, 10 oder eindeutiger Name'),
            'raum' => $schema->string()->description('Lose in diesen Raum legen: R3, 3 oder eindeutiger Name'),
            'gehoert_zu' => $schema->string()->description('Als Zubehör zu diesem Gegenstand: I42 oder 42'),
        ];
    }

    /** JSON-Schema der Felder (ohne name und ohne Standort). */
    public static function schema(JsonSchema $schema): array
    {
        return [
            'beschreibung' => $schema->string()->description('Beschreibung'),
            'marke' => $schema->string()->description('Marke, z. B. Bosch'),
            'modell' => $schema->string()->description('Modellbezeichnung'),
            'seriennummer' => $schema->string(),
            'artikelnummer' => $schema->string(),
            'ean' => $schema->string()->description('EAN/Strichcode'),
            'inventarnummer' => $schema->string(),
            'kategorie' => $schema->string()->description('Kategorie: ID oder eindeutiger Name (siehe kategorien-auflisten)'),
            'besitzer' => $schema->string()->description('Besitzer: Personen-ID oder eindeutiger Name (siehe personen-auflisten)'),
            'kaufpreis' => $schema->number()->min(0)->description('Kaufpreis als Zahl, z. B. 129.90'),
            'waehrung' => $schema->string()->description('Währung, drei Buchstaben, Standard CHF'),
            'kaufdatum' => $schema->string()->description('Kaufdatum JJJJ-MM-TT'),
            'garantie_bis' => $schema->string()->description('Garantie bis JJJJ-MM-TT'),
            'haendler' => $schema->string()->description('Händler, z. B. Digitec'),
            'kaufort' => $schema->string()->description('Kaufort, z. B. Filiale oder online'),
            'bestellnummer' => $schema->string(),
            'rechnung_vorhanden' => $schema->boolean()->description('Liegt eine Rechnung vor?'),
            'zustand' => $schema->string()->description('Zustand, z. B. neu, gut, gebraucht'),
            'menge' => $schema->number()->min(0)->description('Menge, Standard 1'),
            'einheit' => $schema->string()->description('Einheit, z. B. Stück, Paar, m'),
            'notizen' => $schema->string(),
        ];
    }
}
