<?php

namespace Tests\Feature\Druck;

use App\Models\Box;
use App\Models\Item;
use App\Models\Room;
use App\Support\Etiketten\EtikettRenderer;
use App\Support\Etiketten\Etikettinhalt;
use App\Support\Etiketten\GerendertesEtikett;
use Imagick;
use Tests\TestCase;

class EtikettRendererTest extends TestCase
{
    private EtikettRenderer $renderer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->renderer = new EtikettRenderer;
    }

    public function test_png_hat_die_druckhoehe_des_bandes_und_ist_schwarz_weiss(): void
    {
        foreach ([12 => 70, 18 => 112, 24 => 128] as $band => $hoehe) {
            foreach (['nur_qr', 'qr_kennung', 'qr_angaben'] as $vorlage) {
                $e = $this->renderer->render(new Etikettinhalt('I145', ['Bohrmaschine', 'Bosch PSB 18', 'B3 Werkzeugkiste']), $vorlage, $band);

                $bild = new Imagick;
                $bild->readImageBlob($e->png);
                $this->assertSame('PNG', $bild->getImageFormat());
                $this->assertSame($hoehe, $bild->getImageHeight(), "{$band} mm / {$vorlage}");
                $this->assertSame($e->breite, $bild->getImageWidth());
                $this->assertLessThanOrEqual(2, $bild->getImageColors(), "{$band} mm / {$vorlage} ist nicht monochrom");
            }
        }
    }

    public function test_qr_enthaelt_nur_die_kennung_in_kleinster_version(): void
    {
        $matrix = $this->renderer->qrMatrix('I145');

        // Version 1 = 21×21 Module
        $this->assertCount(21, $matrix);
    }

    public function test_qr_module_sind_pixelgenau_gezeichnet_mit_ruhezone(): void
    {
        foreach ([9, 12, 18, 24] as $band) {
            $e = $this->renderer->render(new Etikettinhalt('B12'), 'qr_kennung', $band);
            $matrix = $this->renderer->qrMatrix('B12');
            [$pixel, $breite] = $this->pixel($e);
            ['x' => $x0, 'y' => $y0, 'modul' => $m, 'module' => $n] = $e->qr;

            $this->assertSame(count($matrix), $n);
            for ($my = 0; $my < $n; $my++) {
                for ($mx = 0; $mx < $n; $mx++) {
                    // jedes Pixel des Moduls prüfen, nicht nur die Mitte
                    for ($dy = 0; $dy < $m; $dy++) {
                        for ($dx = 0; $dx < $m; $dx++) {
                            $dunkel = $pixel[($y0 + $my * $m + $dy) * $breite + $x0 + $mx * $m + $dx] < 128;
                            $this->assertSame($matrix[$my][$mx], $dunkel, "{$band} mm: Modul {$mx}/{$my} falsch");
                        }
                    }
                }
            }

            // Waagrecht mindestens 2 Module Ruhezone links vom QR
            $this->assertGreaterThanOrEqual(2 * $m, $x0);
            for ($y = 0; $y < $e->hoehe; $y++) {
                for ($x = 0; $x < $x0; $x++) {
                    $this->assertGreaterThan(127, $pixel[$y * $breite + $x], "{$band} mm: Ruhezone links nicht weiss");
                }
            }
        }
    }

    public function test_nur_qr_ist_zentriert(): void
    {
        foreach ([9, 12, 18, 24] as $band) {
            $e = $this->renderer->render(new Etikettinhalt('I145'), 'nur_qr', $band);
            [$links, $rechts, $oben, $unten] = $this->raender($e);

            $this->assertSame($links, $rechts, "{$band} mm: links {$links} px, rechts {$rechts} px");
            $this->assertLessThanOrEqual(1, abs($oben - $unten), "{$band} mm: oben {$oben} px, unten {$unten} px");
        }
    }

    public function test_kennung_steht_rechts_vom_qr_und_ist_senkrecht_zentriert(): void
    {
        $e = $this->renderer->render(new Etikettinhalt('R4'), 'qr_kennung', 24);
        [$pixel, $breite] = $this->pixel($e);
        $textX = $e->qr['x'] + $e->qr['module'] * $e->qr['modul'];

        // Schwarze Pixel rechts vom QR: Oberkante und Unterkante des Textes
        $zeilen = [];
        for ($y = 0; $y < $e->hoehe; $y++) {
            for ($x = $textX + 1; $x < $breite; $x++) {
                if ($pixel[$y * $breite + $x] < 128) {
                    $zeilen[] = $y;
                    break;
                }
            }
        }
        $this->assertNotEmpty($zeilen, 'Kein Text rechts vom QR-Code');
        $oben = min($zeilen);
        $unten = $e->hoehe - 1 - max($zeilen);
        $this->assertLessThanOrEqual(3, abs($oben - $unten), "Text oben {$oben} px, unten {$unten} px");
    }

    public function test_langer_text_wird_gekuerzt_nicht_verkleinert(): void
    {
        $lang = str_repeat('Sehr langer Gegenstandsname ', 10);
        $e = $this->renderer->render(new Etikettinhalt('I1', [$lang, 'Marke Modell']), 'qr_angaben', 24);

        $this->assertStringEndsWith('…', $e->zeilen[1]);
        $maxBreite = $e->qr['x'] + $e->qr['module'] * $e->qr['modul']
            + (int) round((2 * 1.5 + config('etiketten.max_text_mm')) * 180 / 25.4) + 2 * $e->qr['modul'] + 2;
        $this->assertLessThanOrEqual($maxBreite, $e->breite);

        // Alle Zeilen sind noch da (Schrift nicht verkleinert, nichts weggefallen)
        $kurz = $this->renderer->render(new Etikettinhalt('I1', ['Kurz', 'Marke Modell']), 'qr_angaben', 24);
        $this->assertCount(count($kurz->zeilen), $e->zeilen);
        $this->assertSame('Marke Modell', $e->zeilen[2]);
        $this->assertGreaterThan($kurz->breite, $e->breite);
    }

    public function test_laenge_richtet_sich_nach_dem_inhalt(): void
    {
        $kurz = $this->renderer->render(new Etikettinhalt('I1', ['Zelt']), 'qr_angaben', 24);
        $lang = $this->renderer->render(new Etikettinhalt('I1', ['Zelt mit Vorzelt und Heringen']), 'qr_angaben', 24);

        $this->assertGreaterThan($kurz->breite, $lang->breite);
    }

    public function test_zu_viele_zeilen_fallen_weg_statt_zu_kleiner_schrift(): void
    {
        config(['etiketten.min_schrift_px' => 30]);
        $e = $this->renderer->render(new Etikettinhalt('I1', ['Name', 'Marke', 'Ort']), 'qr_angaben', 18);

        $this->assertLessThan(4, count($e->zeilen));
        $this->assertSame('I1', $e->zeilen[0]);
    }

    public function test_12_mm_faellt_von_angaben_auf_kennung_zurueck(): void
    {
        $e = $this->renderer->render(new Etikettinhalt('I1', ['Bohrmaschine']), 'qr_angaben', 12);

        $this->assertSame('qr_kennung', $e->vorlage);
        $this->assertSame(['I1'], $e->zeilen);
    }

    public function test_9_mm_nur_kennung_und_modul_2_px_bei_jeder_ruhezone(): void
    {
        $e = $this->renderer->render(new Etikettinhalt('I1234', ['Bohrmaschine']), 'qr_angaben', 9);
        $this->assertSame('qr_kennung', $e->vorlage);
        $this->assertSame(['I1234'], $e->zeilen);
        $this->assertSame(50, $e->hoehe);

        // 50 px: 21, 23 oder 25 Module → immer 2 px; Standard RZ 1 (Teststreifen 10.12.2026)
        foreach ([0, 1, 2] as $rz) {
            $qr = $this->renderer->render(new Etikettinhalt('I145'), 'nur_qr', 9, ['ruhezone' => $rz]);
            $this->assertSame(2, $qr->qr['modul'], "Ruhezone {$rz}");
        }
        $this->assertSame(1, config('etiketten.baender.9.ruhezone'));
    }

    public function test_kleinere_ruhezone_gibt_groessere_module(): void
    {
        $rz0 = $this->renderer->render(new Etikettinhalt('I145'), 'nur_qr', 12, ['ruhezone' => 0]);
        $rz2 = $this->renderer->render(new Etikettinhalt('I145'), 'nur_qr', 12, ['ruhezone' => 2]);

        // 70 px: 21 Module × 3 px ohne Ruhezone, 25 Module × 2 px mit 2 Modulen
        $this->assertSame(3, $rz0->qr['modul']);
        $this->assertSame(2, $rz2->qr['modul']);
    }

    public function test_gleicher_inhalt_gibt_dieselbe_datei(): void
    {
        $a = $this->renderer->render(new Etikettinhalt('B10', ['Werkzeug']), 'qr_angaben', 18);
        $b = $this->renderer->render(new Etikettinhalt('B10', ['Werkzeug']), 'qr_angaben', 18);

        $this->assertSame(md5($a->png), md5($b->png));
    }

    public function test_inhalt_fuer_gegenstand_box_und_raum(): void
    {
        $raum = Room::factory()->create(['name' => 'Keller']);
        $box = Box::factory()->create(['name' => 'Werkzeugkiste', 'room_id' => $raum->id, 'is_in_inbox' => false]);
        $item = Item::factory()->inBox($box)->create(['name' => 'Bohrmaschine', 'brand' => 'Bosch', 'model' => 'PSB 18']);

        $this->assertSame(['Bohrmaschine', 'Bosch PSB 18', "B{$box->id} Werkzeugkiste"], Etikettinhalt::aus($item)->zeilen);
        $this->assertSame("I{$item->id}", Etikettinhalt::aus($item)->kennung);
        $this->assertSame(['Werkzeugkiste', "R{$raum->id} Keller"], Etikettinhalt::aus($box)->zeilen);
        $this->assertSame(['Schrauben M4–M8', "R{$raum->id} Keller"], Etikettinhalt::aus($box, ' Schrauben M4–M8 ')->zeilen);
        $this->assertSame(['Keller'], Etikettinhalt::aus($raum)->zeilen);
    }

    public function test_umlaute_und_sonderzeichen_werden_gerendert(): void
    {
        $e = $this->renderer->render(new Etikettinhalt('B1', ['Zubehör «Süd» 5½ €']), 'qr_angaben', 24);

        $this->assertSame('Zubehör «Süd» 5½ €', $e->zeilen[1]);
    }

    /** @return array{0: list<int>, 1: int} Grauwerte 0..255, Breite */
    private function pixel(GerendertesEtikett $e): array
    {
        $bild = new Imagick;
        $bild->readImageBlob($e->png);

        return [$bild->exportImagePixels(0, 0, $e->breite, $e->hoehe, 'I', Imagick::PIXEL_CHAR), $e->breite];
    }

    /** Weisse Ränder um alle schwarzen Pixel: [links, rechts, oben, unten] */
    private function raender(GerendertesEtikett $e): array
    {
        [$pixel, $breite] = $this->pixel($e);
        $minX = $minY = PHP_INT_MAX;
        $maxX = $maxY = -1;
        for ($y = 0; $y < $e->hoehe; $y++) {
            for ($x = 0; $x < $breite; $x++) {
                if ($pixel[$y * $breite + $x] < 128) {
                    $minX = min($minX, $x);
                    $maxX = max($maxX, $x);
                    $minY = min($minY, $y);
                    $maxY = max($maxY, $y);
                }
            }
        }

        return [$minX, $breite - 1 - $maxX, $minY, $e->hoehe - 1 - $maxY];
    }
}
