<?php

namespace App\Actions\Druck;

use App\Actions\ActionException;
use App\Models\PrintJob;
use App\Models\User;
use App\Support\Etiketten\EtikettRenderer;
use App\Support\Etiketten\Etikettinhalt;
use App\Support\Etiketten\GerendertesEtikett;
use App\Support\Etiketten\Vorlagen;
use Illuminate\Support\Facades\DB;

/**
 * Legt einen Druckauftrag an: rendert alle Etiketten jetzt (der Agent druckt genau
 * das, was die Vorschau zeigte) und stellt ihn als «pending» in die Warteschlange.
 * Ein Auftrag = ein Streifen: eine Bandbreite, eine Vorlage.
 */
class DruckauftragErstellen
{
    public function __construct(private EtikettenRendern $rendern, private EtikettRenderer $renderer) {}

    /**
     * @param  list<array{art: string, ziel: \Illuminate\Database\Eloquent\Model, override: ?string}>  $ziele
     * @return array{auftrag: PrintJob, hinweise: list<string>}
     */
    public function handle(User $user, string $quelle, string $vorlage, int $bandbreite, array $ziele, string $schnitt = 'kette'): array
    {
        if ($ziele === []) {
            throw new ActionException('Keine Etiketten zum Drucken.', 422);
        }
        if (! in_array($schnitt, PrintJob::SCHNITTE, true)) {
            throw new ActionException("Unbekannter Schnittmodus «{$schnitt}». Erlaubt: kette, einzeln.", 422);
        }

        $ergebnis = $this->rendern->handle($ziele, $vorlage, $bandbreite);

        $etiketten = [];
        foreach ($ziele as $i => $z) {
            $etiketten[] = [$ergebnis['etiketten'][$i], $z['art'], $z['ziel']->id, $z['override']];
        }

        $auftrag = $this->speichern($user, $quelle, $bandbreite, $ergebnis['vorlage'], $schnitt, $etiketten);

        return ['auftrag' => $auftrag, 'hinweise' => $ergebnis['hinweise']];
    }

    /**
     * Teststreifen zum Kalibrieren: dieselbe Kennung mit Ruhezone 0, 1 und 2 Modulen
     * (Beschriftung «RZ 0» usw.), danach «Nur QR» mit der eingestellten Ruhezone,
     * um die Zentrierung und die Rand-Korrektur des Agents zu prüfen.
     */
    public function teststreifen(?User $user, int $bandbreite, string $kennung = 'I145', string $quelle = 'web'): PrintJob
    {
        EtikettenRendern::pruefen(Vorlagen::QR_KENNUNG, $bandbreite, 1);
        $inhalt = new Etikettinhalt(strtoupper($kennung));

        $etiketten = [];
        foreach ([0, 1, 2] as $rz) {
            $etiketten[] = [$this->renderer->render($inhalt, Vorlagen::QR_KENNUNG, $bandbreite, ['ruhezone' => $rz, 'beschriftung' => "RZ {$rz}"]), null, null, "RZ {$rz}"];
        }
        $etiketten[] = [$this->renderer->render($inhalt, Vorlagen::NUR_QR, $bandbreite), null, null, null];

        return $this->speichern($user, $quelle, $bandbreite, 'test', 'kette', $etiketten);
    }

    /** @param  list<array{0: GerendertesEtikett, 1: ?string, 2: ?int, 3: ?string}>  $etiketten */
    private function speichern(?User $user, string $quelle, int $bandbreite, string $vorlage, string $schnitt, array $etiketten): PrintJob
    {
        return DB::transaction(function () use ($user, $quelle, $bandbreite, $vorlage, $schnitt, $etiketten) {
            $auftrag = PrintJob::create([
                'quelle' => $quelle,
                'bandbreite' => $bandbreite,
                'vorlage' => $vorlage,
                'schnitt' => $schnitt,
                'user_id' => $user?->id,
            ]);

            foreach ($etiketten as $pos => [$etikett, $art, $zielId, $override]) {
                $auftrag->items()->create([
                    'position' => $pos + 1,
                    'art' => $art,
                    'ziel_id' => $zielId,
                    'kennung' => $etikett->kennung,
                    'override_text' => $override,
                    'breite_px' => $etikett->breite,
                    'hoehe_px' => $etikett->hoehe,
                    'png_base64' => $etikett->base64(),
                ]);
            }

            return $auftrag->load('items');
        });
    }
}
