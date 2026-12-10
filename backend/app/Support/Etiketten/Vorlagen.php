<?php

namespace App\Support\Etiketten;

/**
 * Die drei Etikett-Vorlagen und welche auf welchem Band geht.
 */
final class Vorlagen
{
    public const NUR_QR = 'nur_qr';
    public const QR_KENNUNG = 'qr_kennung';
    public const QR_ANGABEN = 'qr_angaben';

    public const ALLE = [self::NUR_QR, self::QR_KENNUNG, self::QR_ANGABEN];

    public const NAMEN = [
        self::NUR_QR => 'Nur QR',
        self::QR_KENNUNG => 'QR + Kennung',
        self::QR_ANGABEN => 'QR + Angaben',
    ];

    /** @return list<int> erlaubte Bandbreiten in mm */
    public static function bandbreiten(): array
    {
        return array_keys(config('etiketten.baender'));
    }

    public static function bandErlaubt(int $mm): bool
    {
        return in_array($mm, self::bandbreiten(), true);
    }

    /**
     * Vorlage, die auf diesem Band tatsächlich gedruckt wird, und ein Hinweis, falls
     * sie abweicht (9 und 12 mm: «QR + Angaben» → «QR + Kennung»).
     *
     * @return array{0: string, 1: ?string}
     */
    public static function fuerBand(string $vorlage, int $bandbreite): array
    {
        if ($vorlage === self::QR_ANGABEN && ! config("etiketten.baender.{$bandbreite}.angaben")) {
            return [self::QR_KENNUNG, "Auf {$bandbreite}-mm-Band passt «QR + Angaben» nicht lesbar. Gedruckt wird «QR + Kennung»."];
        }

        return [$vorlage, null];
    }
}
