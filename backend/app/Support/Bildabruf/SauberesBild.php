<?php

namespace App\Support\Bildabruf;

use App\Actions\ActionException;
use Imagick;
use Throwable;

/**
 * Prüft heruntergeladene Bytes per Magic Bytes (JPEG, PNG, WebP, GIF) und
 * kodiert das Bild mit der Bildbibliothek neu. Gespeichert wird nur das neu
 * kodierte Bild: ohne Metadaten, ohne angehängte Daten, nur das erste Bild
 * (GIF), lange Kante höchstens 2048 px.
 *
 * Ausgabe: JPEG bleibt JPEG, WebP bleibt WebP (falls schreibbar), PNG und GIF werden PNG
 * (Transparenz bleibt erhalten).
 *
 * Wie ResizedImage: Imagick, falls vorhanden (Docker-Image), sonst GD.
 */
class SauberesBild
{
    public const MAX_KANTE = 2048;

    /** Schutz gegen «Dekompressionsbomben»: winzige Datei, riesiges Bild */
    public const MAX_PIXEL = 40_000_000;

    private const QUALITAET = 88;

    /** 'jpeg', 'png', 'webp', 'gif' oder null */
    public static function typ(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'jpeg',
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => 'png',
            str_starts_with($bytes, 'GIF87a'), str_starts_with($bytes, 'GIF89a') => 'gif',
            strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP' => 'webp',
            default => null,
        };
    }

    /**
     * @return array{inhalt: string, ext: string, mime: string, breite: int, hoehe: int}
     *
     * @throws ActionException 422 kein Bild, nicht lesbar oder zu viele Pixel
     */
    public function bereinigen(string $bytes, ?string $contentType = null): array
    {
        $typ = self::typ($bytes);
        if ($typ === null) {
            $hinweis = $contentType ? ' (der Server meldet «'.mb_substr(strtok($contentType, ';'), 0, 60).'»)' : '';
            throw new ActionException("Unter dieser Adresse liegt kein Bild im Format JPEG, PNG, WebP oder GIF{$hinweis}. Bitte die direkte Bild-Adresse angeben.", 422);
        }

        $masse = @getimagesizefromstring($bytes);
        if ($masse === false || $masse[0] < 1 || $masse[1] < 1) {
            throw new ActionException('Das Bild ist beschädigt oder lässt sich nicht lesen.', 422);
        }
        if ($masse[0] * $masse[1] > self::MAX_PIXEL) {
            throw new ActionException("Das Bild ist mit {$masse[0]} × {$masse[1]} Pixeln zu gross.", 422);
        }

        try {
            $ergebnis = extension_loaded('imagick') ? $this->mitImagick($bytes, $typ) : $this->mitGd($bytes, $typ);
        } catch (ActionException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            throw new ActionException('Das Bild lässt sich nicht verarbeiten.', 422);
        }

        // Das Ergebnis selbst noch einmal prüfen
        if (self::typ($ergebnis['inhalt']) === null || ! ($neu = @getimagesizefromstring($ergebnis['inhalt']))) {
            throw new ActionException('Das Bild lässt sich nicht verarbeiten.', 422);
        }

        return $ergebnis + ['breite' => $neu[0], 'hoehe' => $neu[1]];
    }

    private function zielformat(string $typ, bool $webpMoeglich): string
    {
        return match ($typ) {
            'jpeg' => 'jpeg',
            'webp' => $webpMoeglich ? 'webp' : 'png',
            default => 'png',
        };
    }

    /** @return array{inhalt: string, ext: string, mime: string} */
    private function mitImagick(string $bytes, string $typ): array
    {
        $alle = new Imagick;
        $alle->readImageBlob($bytes);
        $alle->setFirstIterator();
        $bild = $alle->getImage(); // nur das erste Bild (GIF-Animationen)
        $alle->clear();

        if (method_exists($bild, 'autoOrient')) {
            $bild->autoOrient();
        }
        if ($bild->getImageWidth() > self::MAX_KANTE || $bild->getImageHeight() > self::MAX_KANTE) {
            $bild->thumbnailImage(self::MAX_KANTE, self::MAX_KANTE, true);
        }
        $bild->stripImage();

        $ziel = $this->zielformat($typ, in_array('WEBP', Imagick::queryFormats('WEBP'), true));
        $bild->setImageFormat($ziel);
        if ($ziel !== 'png') {
            $bild->setImageCompressionQuality(self::QUALITAET);
        }
        $inhalt = $bild->getImageBlob();
        $bild->clear();

        return ['inhalt' => $inhalt, 'ext' => $ziel === 'jpeg' ? 'jpg' : $ziel, 'mime' => "image/{$ziel}"];
    }

    /** @return array{inhalt: string, ext: string, mime: string} */
    private function mitGd(string $bytes, string $typ): array
    {
        $bild = @imagecreatefromstring($bytes);
        if ($bild === false) {
            throw new ActionException('Das Bild ist beschädigt oder lässt sich nicht lesen.', 422);
        }

        if ($typ === 'jpeg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data('data://image/jpeg;base64,'.base64_encode($bytes));
            $bild = match ((int) ($exif['Orientation'] ?? 1)) {
                3 => imagerotate($bild, 180, 0),
                6 => imagerotate($bild, -90, 0),
                8 => imagerotate($bild, 90, 0),
                default => $bild,
            };
        }

        [$b, $h] = [imagesx($bild), imagesy($bild)];
        $faktor = min(1, self::MAX_KANTE / max($b, $h));
        if ($faktor < 1) {
            $bild = imagescale($bild, max(1, (int) round($b * $faktor)), max(1, (int) round($h * $faktor)));
        }

        $ziel = $this->zielformat($typ, function_exists('imagewebp'));
        imagealphablending($bild, false);
        imagesavealpha($bild, true);

        ob_start();
        match ($ziel) {
            'jpeg' => imagejpeg($bild, null, self::QUALITAET),
            'webp' => imagewebp($bild, null, self::QUALITAET),
            default => imagepng($bild, null, 6),
        };
        $inhalt = (string) ob_get_clean();

        return ['inhalt' => $inhalt, 'ext' => $ziel === 'jpeg' ? 'jpg' : $ziel, 'mime' => "image/{$ziel}"];
    }
}
