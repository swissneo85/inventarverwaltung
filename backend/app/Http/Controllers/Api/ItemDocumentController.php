<?php

namespace App\Http\Controllers\Api;

use App\Actions\Documents\StoreDocument;
use App\Models\Item;
use App\Models\ItemDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ItemDocumentController extends BaseApiController
{
    public function index($itemId)
    {
        $item = Item::findOrFail($itemId);
        return $this->success($item->documents()->get());
    }

    public function store(Request $request, StoreDocument $store, $itemId)
    {
        $item = Item::findOrFail($itemId);

        $request->validate(StoreDocument::rules());

        $document = $store->handle($item, $request->file('file'), $request->input('type'));

        return $this->success($document, 'Dokument hochgeladen', 201);
    }

    public function destroy($itemId, $documentId)
    {
        $document = ItemDocument::where('item_id', $itemId)->findOrFail($documentId);
        Storage::disk('public')->delete($document->file_path);
        $document->delete();
        return $this->success(null, 'Dokument gelöscht');
    }
}
