<?php

namespace App\Http\Controllers\Api;

use App\Actions\Items\CreateItem;
use App\Actions\Items\DeleteItem;
use App\Actions\Items\MoveItem;
use App\Actions\Items\SearchItems;
use App\Actions\Items\UpdateItem;
use App\Models\Item;
use App\Models\Room;
use App\Models\Box;
use App\Support\IdResolver;
use App\Support\ItemRules;
use Illuminate\Http\Request;

class ItemController extends BaseApiController
{
    /**
     * Alle Items auflisten
     */
    public function index(Request $request, SearchItems $search)
    {
        $items = $search->paginate($request->user(), $request->all());
        $this->hidePriceIfNeeded($items);

        return $this->success($items);
    }

    /**
     * Live-Counts für die Quick-Filter-Chips, basierend auf den aktuell
     * angewendeten Basis-Filtern (Raum/Kategorie/Besitzer/Suche/Status).
     */
    public function filterCounts(Request $request, SearchItems $search)
    {
        return $this->success($search->counts($request->user(), $request->all()));
    }

    /**
     * Distinct-Werte für Autocomplete (Whitelist-geprüft)
     */
    public function fieldSuggestions(Request $request)
    {
        $allowed = ['brand', 'model', 'purchase_location'];
        $field = $request->get('field');

        if (!in_array($field, $allowed, true)) {
            return $this->error('Ungültiges Feld', 422);
        }

        $values = Item::whereNotNull($field)
            ->where($field, '!=', '')
            ->distinct()
            ->orderBy($field)
            ->pluck($field)
            ->values();

        return $this->success($values);
    }

    /**
     * Inbox-Items auflisten
     */
    public function inbox(Request $request)
    {
        $items = Item::with(['category', 'coverImage'])
            ->visibleToUser($request->user())
            ->where('is_in_inbox', true)
            ->orderBy('created_at', 'desc')
            ->paginate($request->get('per_page', 50));
        $this->hidePriceIfNeeded($items);

        return $this->success($items);
    }


    /**
     * Item erstellen
     */
    public function store(Request $request, CreateItem $create)
    {
        $item = $create->handle($request->validate(ItemRules::create()));
        $item->load(['category', 'person', 'loanedToPerson', 'room', 'box']);
        $this->hidePriceIfNeeded($item);

        return $this->success($item, 'Item erstellt', 201);
    }

    /**
     * Item anzeigen (Zahl oder Anzeige-ID wie I42)
     */
    public function show(Request $request, $id)
    {
        $item = IdResolver::item($id);

        if (!$item || !$request->user()->canViewCategory($item->category_id)) {
            return $this->error('Item nicht gefunden', 404);
        }

        $item->load([
            'category', 'subcategory', 'person', 'loanedToPerson', 'room', 'box.room', 'documents',
            'parentItem.room', 'parentItem.box.room',
            'parentItem.parentItem.room', 'parentItem.parentItem.box.room',
            'parentItem.parentItem.parentItem.room', 'parentItem.parentItem.parentItem.box.room',
            'childItems' => fn($q) => $q->with(['category', 'coverImage'])->orderBy('name'),
        ]);
        $item->qr_code_image = $item->qr_token ? $item->getQrCodeImageBase64() : null;
        $this->hidePriceIfNeeded($item);

        return $this->success($item);
    }

    /**
     * Item bearbeiten
     */
    public function update(Request $request, UpdateItem $update, $id)
    {
        $item = Item::find($id);

        if (!$item) {
            return $this->error('Item nicht gefunden', 404);
        }

        $item = $update->handle($item, $request->validate(ItemRules::update()));
        $item->load(['category', 'person', 'loanedToPerson', 'room', 'box']);
        $this->hidePriceIfNeeded($item);

        return $this->success($item, 'Item aktualisiert');
    }

    /**
     * Item löschen
     */
    public function destroy(Request $request, DeleteItem $delete, $id)
    {
        $item = Item::find($id);

        if (!$item) {
            return $this->error('Item nicht gefunden', 404);
        }

        $delete->handle($item);

        return $this->success(null, 'Item gelöscht');
    }

    /**
     * Zubehör-Items (Kinder) eines Items
     */
    public function childItems(Request $request, $id)
    {
        $item = Item::find($id);

        if (!$item || !$request->user()->canViewCategory($item->category_id)) {
            return $this->error('Item nicht gefunden', 404);
        }

        $items = $item->childItems()
            ->visibleToUser($request->user())
            ->with(['category', 'room', 'box.room', 'coverImage',
                'parentItem.room', 'parentItem.box.room'])
            ->orderBy('name')
            ->get();
        $this->hidePriceIfNeeded($items);

        return $this->success($items);
    }

    /**
     * Item einem anderen Item zuweisen (Zubehör)
     */
    public function assignToItem(Request $request, MoveItem $move, $id)
    {
        $item = Item::find($id);

        if (!$item) {
            return $this->error('Item nicht gefunden', 404);
        }

        $request->validate([
            'parent_item_id' => 'required|exists:items,id',
        ]);

        $move->toItem($item, Item::find($request->parent_item_id));

        return $this->success($item->load('parentItem'), 'Item zugewiesen');
    }

    /**
     * Item einem Raum zuweisen
     */
    public function assignToRoom(Request $request, MoveItem $move, $id)
    {
        $item = Item::find($id);

        if (!$item) {
            return $this->error('Item nicht gefunden', 404);
        }

        $request->validate([
            'room_id' => 'required|exists:rooms,id',
        ]);

        $move->toRoom($item, Room::find($request->room_id));

        return $this->success($item->load('room'), 'Item zugewiesen');
    }

    /**
     * Item einer Box zuweisen
     */
    public function assignToBox(Request $request, MoveItem $move, $id)
    {
        $item = Item::find($id);

        if (!$item) {
            return $this->error('Item nicht gefunden', 404);
        }

        $request->validate([
            'box_id' => 'required|exists:boxes,id',
        ]);

        $move->toBox($item, Box::find($request->box_id));

        return $this->success($item->load('box'), 'Item zugewiesen');
    }

    /**
     * Item in Inbox verschieben
     */
    public function moveToInbox(Request $request, MoveItem $move, $id)
    {
        $item = Item::find($id);

        if (!$item) {
            return $this->error('Item nicht gefunden', 404);
        }

        $move->toInbox($item);

        return $this->success($item, 'Item in Inbox verschoben');
    }

    /**
     * QR-Code generieren
     */
    public function generateQrCode(Request $request, $id)
    {
        $item = Item::find($id);

        if (!$item) {
            return $this->error('Item nicht gefunden', 404);
        }

        $token = $item->generateQrCode();
        $qrImage = $item->getQrCodeImageBase64();

        return $this->success([
            'qr_token' => $token,
            'qr_code_url' => $item->qr_code_url,
            'qr_code_image' => $qrImage,
        ], 'QR-Code generiert');
    }

    /**
     * Nach QR-Code scannen
     */
    public function scanQrCode(Request $request)
    {
        $request->validate([
            'token' => 'required|string',
        ]);

        $item = Item::findByQrToken($request->token);
        if ($item) {
            $item->load(['category', 'room', 'box']);
            $this->hidePriceIfNeeded($item);
            return $this->success([
                'type' => 'item',
                'data' => $item,
            ]);
        }

        $box = Box::findByQrToken($request->token);
        if ($box) {
            return $this->success([
                'type' => 'box',
                'data' => $box->load(['room'])->loadCount('items'),
            ]);
        }

        return $this->error('QR-Code nicht gefunden', 404);
    }

}