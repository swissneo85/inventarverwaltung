<?php

namespace App\Support\Etiketten;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use Imagick;
use ImagickDraw;
use ImagickPixel;
use InvalidArgumentException;

/**
 * Rendert ein Etikett als monochromes PNG in Druckauflösung (180 dpi, 1 Bit).
 * Die Höhe ist die bedruckbare Höhe des Bandes (config/etiketten.php), die Länge
 * richtet sich nach dem Inhalt.
 *
 * QR-Code: Inhalt nur die Kennung (I145), Fehlerkorrektur M, kleinste Version.
 * Die Module werden als ganze Pixel gesetzt (kein Skalieren, nichts verschmiert).
 * Text: DejaVu Sans aus resources/fonts, ohne Kantenglättung. Zu lange Zeilen werden
 * mit «…» gekürzt, nie unter config('etiketten.min_schrift_px') verkleinert.
 *
 * Layout:
 *   nur_qr      QR waagrecht und senkrecht zentriert, links = rechts
 *   qr_kennung  QR links, Kennung gross/fett rechts, senkrecht zentriert
 *   qr_angaben  QR links, rechts Kennung (fett) und darunter die Zeilen aus Etikettinhalt
 */
final class EtikettRenderer
{
    /** DejaVu Sans: Versalhöhe in em */
    private const VERSAL = 0.729;

    /** Zeilenhöhe und Lage der Grundlinie in der Zeile (em), für qr_angaben */
    private const ZEILE = 1.1;
    private const GRUNDLINIE = 0.86;

    /** Die Kennung ist in qr_angaben so viel grösser als die übrigen Zeilen */
    private const KENNUNG_FAKTOR = 1.25;

    /** qr_kennung: Schriftgrösse = Höhe × Faktor */
    private const KENNUNG_GROSS = 0.5;

    private ?Imagick $messbild = null;

    /**
     * @param  array{ruhezone?: int, beschriftung?: string}  $optionen
     *         ruhezone: senkrechte Ruhezone in Modulen statt der aus der Konfiguration (Teststreifen)
     *         beschriftung: anderer Text statt der Kennung neben dem QR (Teststreifen «RZ 1»)
     */
    public function render(Etikettinhalt $inhalt, string $vorlage, int $bandbreite, array $optionen = []): GerendertesEtikett
    {
        $band = config("etiketten.baender.{$bandbreite}");
        if (! $band) {
            throw new InvalidArgumentException("Bandbreite {$bandbreite} mm wird nicht unterstützt.");
        }
        if (! in_array($vorlage, Vorlagen::ALLE, true)) {
            throw new InvalidArgumentException("Unbekannte Vorlage «{$vorlage}».");
        }
        [$vorlage] = Vorlagen::fuerBand($vorlage, $bandbreite);

        $hoehe = (int) $band['hoehe_px'];
        $kennung = strtoupper($inhalt->kennung);
        $matrix = $this->qrMatrix($kennung);
        $module = count($matrix);

        // Modulgrösse: so gross wie möglich, mit der Ruhezone oben und unten
        $ruhezone = max(0, (int) ($optionen['ruhezone'] ?? $band['ruhezone']));
        $modul = intdiv($hoehe, $module + 2 * $ruhezone);
        if ($modul < 1) {
            throw new InvalidArgumentException("QR-Code für «{$kennung}» passt nicht auf {$bandbreite} mm.");
        }
        $qr = $module * $modul;
        $oben = intdiv($hoehe - $qr, 2);
        // Waagrecht mindestens 2 Module, und nicht weniger als oben (sieht sonst schief aus)
        $seitlich = max(2 * $modul, $oben);

        $textX = $seitlich + $qr + max(2 * $modul, $this->px(config('etiketten.abstand_mm')));
        $maxText = $this->px(config('etiketten.max_text_mm'));

        $zeilen = match ($vorlage) {
            Vorlagen::NUR_QR => [],
            Vorlagen::QR_KENNUNG => $this->kennungZeile($optionen['beschriftung'] ?? $kennung, $hoehe, $maxText),
            Vorlagen::QR_ANGABEN => $this->angabenZeilen($optionen['beschriftung'] ?? $kennung, $inhalt->zeilen, $hoehe, $maxText),
        };

        if ($zeilen) {
            $textBreite = max(array_column($zeilen, 'breite'));
            $breite = $textX + $textBreite + $this->px(config('etiketten.rand_rechts_mm'));
        } else {
            $breite = $qr + 2 * $seitlich;
        }

        $bild = new Imagick;
        $bild->newImage($breite, $hoehe, new ImagickPixel('white'));

        $this->qrZeichnen($bild, $matrix, $modul, $seitlich, $oben);
        foreach ($zeilen as $z) {
            $bild->annotateImage($this->stift($z['groesse'], $z['fett']), $textX, $z['grundlinie'], 0, $z['text']);
        }

        return new GerendertesEtikett(
            png: $this->alsPng($bild),
            breite: $breite,
            hoehe: $hoehe,
            kennung: $kennung,
            vorlage: $vorlage,
            qr: ['x' => $seitlich, 'y' => $oben, 'modul' => $modul, 'module' => $module],
            zeilen: array_column($zeilen, 'text'),
        );
    }

    /**
     * QR-Matrix der Kennung: Zeilen von oben nach unten, true = dunkel.
     * Fehlerkorrektur M, kleinste Version (bacon wählt sie selbst, Kennungen
     * aus Grossbuchstaben und Ziffern gehen im Alphanumerik-Modus).
     *
     * @return list<list<bool>>
     */
    public function qrMatrix(string $inhalt): array
    {
        $matrix = Encoder::encode($inhalt, ErrorCorrectionLevel::M())->getMatrix();
        $n = $matrix->getWidth();

        $zeilen = [];
        for ($y = 0; $y < $n; $y++) {
            $zeile = [];
            for ($x = 0; $x < $n; $x++) {
                $zeile[] = $matrix->get($x, $y) === 1;
            }
            $zeilen[] = $zeile;
        }

        return $zeilen;
    }

    /** @return list<array{text: string, groesse: int, fett: bool, grundlinie: int, breite: int}> */
    private function kennungZeile(string $text, int $hoehe, int $maxText): array
    {
        $groesse = max(config('etiketten.min_schrift_px'), (int) round($hoehe * self::KENNUNG_GROSS));
        $text = $this->kuerzen($text, $groesse, true, $maxText);

        return [[
            'text' => $text,
            'groesse' => $groesse,
            'fett' => true,
            // Versalien senkrecht mittig (Kennungen haben keine Unterlängen)
            'grundlinie' => intdiv($hoehe + (int) round(self::VERSAL * $groesse), 2),
            'breite' => $this->breite($text, $groesse, true),
        ]];
    }

    /**
     * Kennung plus Angaben-Zeilen. Die Schrift wird so gross wie möglich (bis max_schrift_px).
     * Passt sie nicht mit der Mindestgrösse, fällt die letzte Zeile weg (nie kleiner).
     *
     * @param  list<string>  $angaben
     */
    private function angabenZeilen(string $kennung, array $angaben, int $hoehe, int $maxText): array
    {
        $min = (int) config('etiketten.min_schrift_px');
        $max = (int) config('etiketten.max_schrift_px');
        $verfuegbar = $hoehe - 2 * $this->px(0.5);

        $texte = array_merge([$kennung], $angaben);
        while (true) {
            $groesse = min($max, (int) floor($verfuegbar / (self::ZEILE * (count($texte) - 1 + self::KENNUNG_FAKTOR))));
            $groessen = $this->groessen(count($texte), $groesse);
            while ($groesse > $min && $this->blockHoehe($groessen) > $verfuegbar) {
                $groessen = $this->groessen(count($texte), --$groesse);
            }
            if (($groesse >= $min && $this->blockHoehe($groessen) <= $verfuegbar) || count($texte) <= 2) {
                break;
            }
            array_pop($texte);
        }

        $y = intdiv($hoehe - $this->blockHoehe($groessen), 2);
        $zeilen = [];
        foreach ($texte as $i => $text) {
            $g = $groessen[$i];
            $fett = $i === 0;
            $text = $this->kuerzen($text, $g, $fett, $maxText);
            $zeilen[] = [
                'text' => $text,
                'groesse' => $g,
                'fett' => $fett,
                'grundlinie' => $y + (int) round(self::GRUNDLINIE * $g),
                'breite' => $this->breite($text, $g, $fett),
            ];
            $y += (int) ceil(self::ZEILE * $g);
        }

        return $zeilen;
    }

    /** @return list<int> */
    private function groessen(int $anzahl, int $groesse): array
    {
        $kennung = max($groesse, (int) round($groesse * self::KENNUNG_FAKTOR));

        return array_merge([$kennung], array_fill(0, $anzahl - 1, $groesse));
    }

    private function blockHoehe(array $groessen): int
    {
        return array_sum(array_map(fn ($g) => (int) ceil(self::ZEILE * $g), $groessen));
    }

    /** Text auf $max Pixel kürzen, mit «…» am Ende. */
    private function kuerzen(string $text, int $groesse, bool $fett, int $max): string
    {
        if ($this->breite($text, $groesse, $fett) <= $max) {
            return $text;
        }

        $tief = 0;
        $hoch = mb_strlen($text);
        while ($tief < $hoch) {
            $mitte = intdiv($tief + $hoch + 1, 2);
            if ($this->breite(rtrim(mb_substr($text, 0, $mitte)).'…', $groesse, $fett) <= $max) {
                $tief = $mitte;
            } else {
                $hoch = $mitte - 1;
            }
        }

        return rtrim(mb_substr($text, 0, $tief)).'…';
    }

    private function breite(string $text, int $groesse, bool $fett): int
    {
        $this->messbild ??= tap(new Imagick, fn (Imagick $b) => $b->newImage(1, 1, new ImagickPixel('white')));

        return (int) ceil($this->messbild->queryFontMetrics($this->stift($groesse, $fett), $text)['textWidth']);
    }

    private function stift(int $groesse, bool $fett): ImagickDraw
    {
        $stift = new ImagickDraw;
        $stift->setFont(resource_path('fonts/'.($fett ? 'DejaVuSans-Bold.ttf' : 'DejaVuSans.ttf')));
        $stift->setFontSize($groesse);
        $stift->setTextEncoding('UTF-8');
        $stift->setTextAntialias(false);
        $stift->setFillColor(new ImagickPixel('black'));

        return $stift;
    }

    /** Module als ganze Pixelblöcke setzen. */
    private function qrZeichnen(Imagick $bild, array $matrix, int $modul, int $x, int $y): void
    {
        $groesse = count($matrix) * $modul;
        $pixel = [];
        for ($py = 0; $py < $groesse; $py++) {
            $zeile = $matrix[intdiv($py, $modul)];
            for ($px = 0; $px < $groesse; $px++) {
                $wert = $zeile[intdiv($px, $modul)] ? 0 : 255;
                array_push($pixel, $wert, $wert, $wert);
            }
        }

        // RGB statt «I»: In ImageMagick 7 wäre «I» bei einem sRGB-Bild nur der Rotkanal
        $bild->importImagePixels($x, $y, $groesse, $groesse, 'RGB', Imagick::PIXEL_CHAR, $pixel);
    }

    /** 1 Bit Graustufen, 180 dpi im PNG, ohne Zeitstempel (gleicher Inhalt = gleiche Datei). */
    private function alsPng(Imagick $bild): string
    {
        $bild->thresholdImage(0.5 * $bild->getQuantumRange()['quantumRangeLong']);
        $bild->setImageType(Imagick::IMGTYPE_BILEVEL);
        $bild->stripImage();
        $bild->setImageUnits(Imagick::RESOLUTION_PIXELSPERINCH);
        $bild->setImageResolution(config('etiketten.dpi'), config('etiketten.dpi'));
        $bild->setImageFormat('png');
        $bild->setOption('png:bit-depth', '1');
        $bild->setOption('png:color-type', '0');
        $bild->setOption('png:exclude-chunks', 'date,time');

        $png = $bild->getImageBlob();
        $bild->clear();

        return $png;
    }

    private function px(float $mm): int
    {
        return (int) round($mm * config('etiketten.dpi') / 25.4);
    }
}
