<?php

namespace App\Support\Etiketten;

/**
 * Ergebnis des Renderers: monochromes PNG in Druckauflösung plus die Lage des
 * QR-Codes (für Tests und die Kalibrierung).
 */
final class GerendertesEtikett
{
    public function __construct(
        public readonly string $png,
        public readonly int $breite,
        public readonly int $hoehe,
        public readonly string $kennung,
        public readonly string $vorlage,
        /** @var array{x: int, y: int, modul: int, module: int} */
        public readonly array $qr,
        /** @var list<string> tatsächlich gedruckte Textzeilen (nach dem Kürzen) */
        public readonly array $zeilen = [],
    ) {}

    public function base64(): string
    {
        return base64_encode($this->png);
    }

    public function dataUri(): string
    {
        return 'data:image/png;base64,'.$this->base64();
    }

    public function breiteMm(): float
    {
        return round($this->breite * 25.4 / config('etiketten.dpi'), 1);
    }
}
