<?php

namespace App\Support;

use App\Actions\ActionException;
use App\Models\ItemImage;
use Illuminate\Support\Facades\Storage;
use Imagick;

/**
 * Verkleinerte JPEG-Fassung eines Fotos (für Claude über MCP, später auch für die App).
 *
 * - lange Kante höchstens $kante Pixel, nie vergrössert
 * - EXIF-Drehung angewendet, alle Metadaten entfernt (GPS!)
 * - HEIC/HEIF wird zu JPEG (nur mit Imagick, das im Docker-Image installiert ist)
 * - Zwischenspeicher auf der Disk «local» unter thumbs/{foto-id}-{kante}.jpg;
 *   ItemImage löscht ihn beim Löschen mit (forget()).
 *
 * Ohne Imagick (lokale Entwicklung, Tests) übernimmt GD für JPEG, PNG, GIF und WebP.
 */
class ResizedImage
{
    public const KLEIN = 512;

    public const MITTEL = 1024;

    private const QUALITAET = 75;

    /** @throws ActionException wenn die Datei fehlt oder nicht lesbar ist */
    public function jpeg(ItemImage $foto, int $kante = self::MITTEL): string
    {
        $cache = Storage::disk('local');
        $pfad = self::cachePfad($foto->id, $kante);

        if ($cache->exists($pfad)) {
            return $cache->get($pfad);
        }

        $quelle = Storage::disk('public');
        if (! $quelle->exists($foto->path)) {
            throw new ActionException("Die Datei zu Foto {$foto->id} fehlt auf dem Speicher.", 404);
        }

        $bytes = extension_loaded('imagick')
            ? $this->mitImagick($quelle->path($foto->path), $kante)
            : $this->mitGd($quelle->get($foto->path), $kante);

        $cache->put($pfad, $bytes);

        return $bytes;
    }

    /** Zwischengespeicherte Fassungen eines Fotos entfernen. */
    public static function forget(int $fotoId): void
    {
        Storage::disk('local')->delete([self::cachePfad($fotoId, self::KLEIN), self::cachePfad($fotoId, self::MITTEL)]);
    }

    private static function cachePfad(int $fotoId, int $kante): string
    {
        return "thumbs/{$fotoId}-{$kante}.jpg";
    }

    private function mitImagick(string $datei, int $kante): string
    {
        try {
            $bild = new Imagick($datei.'[0]'); // nur das erste Bild (HEIC-Serien, GIF)
            $this->dreheNachExif($bild);
            if ($bild->getImageWidth() > $kante || $bild->getImageHeight() > $kante) {
                $bild->thumbnailImage($kante, $kante, true);
            }
            $bild->stripImage();
            $bild->setImageFormat('jpeg');
            $bild->setImageCompressionQuality(self::QUALITAET);
            $bytes = $bild->getImageBlob();
            $bild->clear();

            return $bytes;
        } catch (\ImagickException $e) {
            throw new ActionException('Das Foto lässt sich nicht lesen ('.$e->getMessage().').', 422);
        }
    }

    private function dreheNachExif(Imagick $bild): void
    {
        $orientierung = $bild->getImageOrientation();
        $hintergrund = new \ImagickPixel('none');

        match ($orientierung) {
            Imagick::ORIENTATION_TOPRIGHT => $bild->flopImage(),
            Imagick::ORIENTATION_BOTTOMRIGHT => $bild->rotateImage($hintergrund, 180),
            Imagick::ORIENTATION_BOTTOMLEFT => $bild->flipImage(),
            Imagick::ORIENTATION_LEFTTOP => $bild->transposeImage(),
            Imagick::ORIENTATION_RIGHTTOP => $bild->rotateImage($hintergrund, 90),
            Imagick::ORIENTATION_RIGHTBOTTOM => $bild->transverseImage(),
            Imagick::ORIENTATION_LEFTBOTTOM => $bild->rotateImage($hintergrund, -90),
            default => null,
        };
        $bild->setImageOrientation(Imagick::ORIENTATION_TOPLEFT);
    }

    private function mitGd(string $inhalt, int $kante): string
    {
        $bild = @imagecreatefromstring($inhalt);
        if ($bild === false) {
            throw new ActionException('Das Foto lässt sich nicht lesen (HEIC braucht Imagick).', 422);
        }

        if (function_exists('exif_read_data') && str_starts_with($inhalt, "\xFF\xD8")) {
            $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($inhalt));
            $bild = match ((int) ($exif['Orientation'] ?? 1)) {
                3 => imagerotate($bild, 180, 0),
                6 => imagerotate($bild, -90, 0),
                8 => imagerotate($bild, 90, 0),
                default => $bild,
            };
        }

        [$b, $h] = [imagesx($bild), imagesy($bild)];
        $faktor = min(1, $kante / max($b, $h));
        if ($faktor < 1) {
            $bild = imagescale($bild, max(1, (int) round($b * $faktor)), max(1, (int) round($h * $faktor)));
        }

        ob_start();
        imagejpeg($bild, null, self::QUALITAET);

        return (string) ob_get_clean();
    }
}
