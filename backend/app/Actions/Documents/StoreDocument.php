<?php

namespace App\Actions\Documents;

use App\Actions\ActionException;
use App\Models\Item;
use App\Models\ItemDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class StoreDocument
{
    public const TYPES = ['quittung', 'anleitung', 'garantie', 'foto', 'sonstiges'];

    private const EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp'];

    public static function rules(): array
    {
        return [
            'file' => 'required|file|max:20480|mimes:pdf,jpg,jpeg,png,gif,webp',
            'type' => 'required|in:' . implode(',', self::TYPES),
        ];
    }

    /**
     * Speichert ein Dokument (Quittung, Anleitung …) zu einem Gegenstand.
     * Endung aus dem Dateiinhalt, siehe StoreImage.
     *
     * @throws ActionException 422 bei ungültigem Dateityp
     */
    public function handle(Item $item, UploadedFile $file, string $type): ItemDocument
    {
        $ext = strtolower((string) $file->guessExtension());
        if (!in_array($ext, self::EXTENSIONS, true)) {
            throw new ActionException('Ungültiger Dateityp', 422);
        }

        $dir = 'documents/items/' . $item->id;
        $name = Str::uuid()->toString() . '.' . $ext;
        Storage::disk('public')->putFileAs($dir, $file, $name);

        return ItemDocument::create([
            'item_id' => $item->id,
            'type' => $type,
            'name' => $file->getClientOriginalName(),
            'file_path' => $dir . '/' . $name,
            'mime_type' => $file->getMimeType(),
            'file_size' => $file->getSize(),
        ]);
    }
}
