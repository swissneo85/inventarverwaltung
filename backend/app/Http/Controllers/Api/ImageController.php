<?php

namespace App\Http\Controllers\Api;

use App\Actions\Images\StoreImage;
use App\Models\Box;
use App\Models\Item;
use App\Models\ItemImage;
use App\Models\Room;
use Illuminate\Http\Request;

class ImageController extends BaseApiController
{
    public function index(string $type, int|string $id)
    {
        $model = $this->resolveModel($type, $id);
        if (!$model) {
            return $this->error('Nicht gefunden', 404);
        }

        return $this->success($model->images()->get());
    }

    public function store(Request $r, string $type, int|string $id)
    {
        $model = $this->resolveModel($type, $id);
        if (!$model) {
            return $this->error('Nicht gefunden', 404);
        }

        $r->validate(StoreImage::RULES);

        $image = app(StoreImage::class)->handle($model, $r->file('image'));

        return $this->success($image, 'Bild hochgeladen', 201);
    }

    public function destroy(int|string $imageId)
    {
        $image = ItemImage::find($imageId);
        if (!$image) {
            return $this->error('Nicht gefunden', 404);
        }

        $image->delete();

        return $this->success(null, 'Bild gelöscht');
    }

    public function reorder(Request $r, string $type, int|string $id)
    {
        $model = $this->resolveModel($type, $id);
        if (!$model) {
            return $this->error('Nicht gefunden', 404);
        }

        $r->validate([
            'order'   => 'required|array',
            'order.*' => 'integer',
        ]);

        foreach ($r->input('order') as $sortOrder => $imageId) {
            $model->images()->where('id', $imageId)->update(['sort_order' => $sortOrder]);
        }

        return $this->success($model->images()->get(), 'Reihenfolge aktualisiert');
    }

    private function resolveModel(string $type, int|string $id): Item|Box|Room|null
    {
        return match ($type) {
            'items' => Item::find($id),
            'boxes' => Box::find($id),
            'rooms' => Room::find($id),
            default => null,
        };
    }
}
