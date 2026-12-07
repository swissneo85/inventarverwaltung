<?php

namespace App\Actions\Druck;

use App\Actions\ActionException;
use App\Support\Etiketten\EtikettRenderer;
use App\Support\Etiketten\Etikettinhalt;
use App\Support\Etiketten\GerendertesEtikett;
use App\Support\Etiketten\Vorlagen;

/**
 * Rendert Etiketten für Vorschau und Auftrag. Prüft Vorlage und Bandbreite und meldet,
 * wenn die Vorlage auf dem Band nicht geht (12 mm: «QR + Angaben» → «QR + Kennung»).
 */
class EtikettenRendern
{
    public function __construct(private EtikettRenderer $renderer) {}

    /**
     * @param  list<array{art: string, ziel: \Illuminate\Database\Eloquent\Model, override: ?string}>  $ziele
     * @return array{etiketten: list<GerendertesEtikett>, vorlage: string, hinweise: list<string>}
     *
     * @throws ActionException 422 bei falscher Vorlage, Bandbreite oder zu vielen Etiketten
     */
    public function handle(array $ziele, string $vorlage, int $bandbreite): array
    {
        self::pruefen($vorlage, $bandbreite, count($ziele));
        [$effektiv, $hinweis] = Vorlagen::fuerBand($vorlage, $bandbreite);

        $etiketten = array_map(
            fn (array $z) => $this->renderer->render(Etikettinhalt::aus($z['ziel'], $z['override']), $effektiv, $bandbreite),
            $ziele,
        );

        return ['etiketten' => $etiketten, 'vorlage' => $effektiv, 'hinweise' => array_values(array_filter([$hinweis]))];
    }

    public static function pruefen(string $vorlage, int $bandbreite, int $anzahl): void
    {
        if (! in_array($vorlage, Vorlagen::ALLE, true)) {
            throw new ActionException("Unbekannte Vorlage «{$vorlage}». Erlaubt: ".implode(', ', Vorlagen::ALLE).'.', 422);
        }
        if (! Vorlagen::bandErlaubt($bandbreite)) {
            throw new ActionException("Bandbreite {$bandbreite} mm wird nicht unterstützt. Erlaubt: ".implode(', ', Vorlagen::bandbreiten()).' mm.', 422);
        }
        $max = config('etiketten.max_etiketten');
        if ($anzahl > $max) {
            throw new ActionException("Höchstens {$max} Etiketten auf einmal.", 422);
        }
    }
}
