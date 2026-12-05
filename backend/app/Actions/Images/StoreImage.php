<?php

namespace App\Actions\Images;

use App\Actions\ActionException;
use App\Models\Box;
use App\Models\Item;
use App\Models\ItemImage;
use App\Models\Room;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class StoreImage
{
    public const RULES = ['image' => 'required|file|mimes:jpeg,jpg,png,gif,webp,heic,heif|max:15360'];

    private const EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif'];

    /**
     * Speichert ein Foto zu einem Gegenstand, einer Box oder einem Raum (hinten angehängt).
     *
     * Die Endung kommt aus dem Dateiinhalt, nicht aus dem Namen vom Client, damit nichts
     * unter einer ausführbaren Endung (z. B. .php) gespeichert wird.
     *
     * @throws ActionException 422 bei ungültigem Dateityp
     */
    public function handle(Item|Box|Room $model, UploadedFile $file): ItemImage
    {
        $ext = strtolower((string) $file->guessExtension());
        if (!in_array($ext, self::EXTENSIONS, true)) {
            throw new ActionException('Ungültiger Dateityp', 422);
        }

        $name = Str::uuid()->toString() . '.' . $ext;
        Storage::disk('public')->putFileAs('images', $file, $name);

        $maxOrder = $model->images()->max('sort_order') ?? -1;

        return $model->images()->create([
            'imageable_type' => get_class($model),
            'imageable_id' => $model->id,
            'filename' => $file->getClientOriginalName(),
            'path' => 'images/' . $name,
            'mime_type' => $file->getMimeType(),
            'size' => $file->getSize(),
            'sort_order' => $maxOrder + 1,
        ]);
    }
}
