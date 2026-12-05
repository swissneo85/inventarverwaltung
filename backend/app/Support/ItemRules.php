<?php

namespace App\Support;

use App\Models\Item;

/**
 * Validierungsregeln für Gegenstände. Gemeinsam für API und MCP-Werkzeuge.
 */
class ItemRules
{
    /** Fremdschlüssel, bei denen ein leerer String «kein Wert» bedeutet. */
    public const FOREIGN_KEYS = ['category_id', 'person_id', 'loaned_to_person_id', 'room_id', 'box_id', 'parent_item_id'];

    /** Felder, die den Standort bestimmen. */
    public const LOCATION_FIELDS = ['room_id', 'box_id', 'parent_item_id', 'is_in_inbox'];

    public static function create(): array
    {
        return ['name' => 'required|string|max:255'] + self::fields();
    }

    public static function update(): array
    {
        return ['name' => 'sometimes|required|string|max:255'] + self::fields();
    }

    private static function fields(): array
    {
        return [
            'description' => 'nullable|string',
            'category_id' => 'nullable|exists:categories,id',
            'subcategory_id' => 'nullable|exists:categories,id',
            'person_id' => 'nullable|exists:persons,id',
            'loaned_to_person_id' => 'nullable|exists:persons,id',
            'brand' => 'nullable|string|max:255',
            'model' => 'nullable|string|max:255',
            'serial_number' => 'nullable|string|max:255',
            'article_number' => 'nullable|string|max:255',
            'ean' => 'nullable|string|max:255',
            'inventory_number' => 'nullable|string|max:255',

            // Standort (nur einer gilt, siehe Actions\Items\MoveItem::exclusiveLocation)
            'room_id' => 'nullable|exists:rooms,id',
            'box_id' => 'nullable|exists:boxes,id',
            'parent_item_id' => 'nullable|exists:items,id',
            'is_in_inbox' => 'nullable|boolean',

            // Menge / Zustand
            'quantity' => 'nullable|numeric|min:0',
            'unit' => 'nullable|string|max:50',
            'condition' => 'nullable|string|max:100',
            'status' => 'nullable|in:' . implode(',', Item::STATUS_VALUES),
            'status_datum' => 'nullable|date',
            'status_notiz' => 'nullable|string',
            'notes' => 'nullable|string',

            // Kaufdaten
            'purchased_at' => 'nullable|date',
            'warranty_until' => 'nullable|date',
            'purchase_price' => 'nullable|numeric|min:0',
            'currency' => 'nullable|string|size:3',
            'purchase_location' => 'nullable|string|max:255',
            'dealer' => 'nullable|string|max:255',
            'order_number' => 'nullable|string|max:255',
            'invoice_present' => 'nullable|boolean',
            'invoice_file' => 'nullable|string',

            // Medien
            'image' => 'nullable|string',
        ];
    }
}
