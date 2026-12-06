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

        return $this->eintragen($model, $name, $file->getClientOriginalName(), (string) $file->getMimeType(), (int) $file->getSize());
    }

    /**
     * Speichert ein bereits geprüftes und neu kodiertes Bild aus dem Speicher
     * (Produktbild von einer URL): gleicher Ordner, gleiche Namensgebung und
     * Reihenfolge wie beim normalen Upload. Verkleinerte Fassungen entstehen
     * wie bei allen Fotos bei Bedarf (App\Support\ResizedImage).
     *
     * @param  array{herkunft?: string, quelle?: ?string, quelle_url?: ?string}  $zusatz
     *
     * @throws ActionException 422 bei ungültigem Dateityp
     */
    public function handleInhalt(Item|Box|Room $model, string $inhalt, string $ext, string $mime, string $dateiname, array $zusatz = []): ItemImage
    {
        if (!in_array($ext, self::EXTENSIONS, true)) {
            throw new ActionException('Ungültiger Dateityp', 422);
        }

        $name = Str::uuid()->toString() . '.' . $ext;
        Storage::disk('public')->put('images/' . $name, $inhalt);

        try {
            return $this->eintragen($model, $name, $dateiname, $mime, strlen($inhalt), $zusatz);
        } catch (\Throwable $e) {
            Storage::disk('public')->delete('images/' . $name);
            throw $e;
        }
    }

    /**
     * Weiteres Foto, das dieselbe Datei wie $vorlage verwendet (ein Produktbild für
     * mehrere gleiche Gegenstände). Die Datei bleibt, bis das letzte Foto mit diesem
     * Pfad gelöscht ist (siehe ItemImage::booted()).
     */
    public function verweisen(Item|Box|Room $model, ItemImage $vorlage, array $zusatz = []): ItemImage
    {
        return $this->eintragen(
            $model,
            basename($vorlage->path),
            $vorlage->filename,
            $vorlage->mime_type,
            (int) $vorlage->size,
            $zusatz,
        );
    }

    private function eintragen(Item|Box|Room $model, string $name, string $dateiname, string $mime, int $groesse, array $zusatz = []): ItemImage
    {
        $maxOrder = $model->images()->max('sort_order') ?? -1;

        return $model->images()->create([
            'imageable_type' => get_class($model),
            'imageable_id' => $model->id,
            'filename' => $dateiname,
            'path' => 'images/' . $name,
            'mime_type' => $mime,
            'size' => $groesse,
            'sort_order' => $maxOrder + 1,
        ] + array_intersect_key($zusatz, array_flip(['herkunft', 'quelle', 'quelle_url'])));
    }
}
