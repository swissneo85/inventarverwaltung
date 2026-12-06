<?php

namespace App\Support\Bildabruf;

use App\Actions\ActionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Kontingent für Produktbilder: höchstens MAX erfolgreiche Uploads pro Benutzer
 * in einem gleitenden Fenster von FENSTER Sekunden.
 *
 * Ablauf: reservieren() belegt vor dem Download einen Platz (atomar, damit
 * gleichzeitige Aufrufe die Grenze nicht überschreiten). Klappt der Upload nicht,
 * gibt freigeben() den Platz zurück – nur Erfolge zählen. Abgelehnte Aufrufe
 * belegen nie einen Platz.
 */
class UploadKontingent
{
    public const MAX = 10;

    public const FENSTER = 60;

    /**
     * @return string Kennung der Reservierung (für freigeben())
     *
     * @throws ActionException 429, wenn das Fenster voll ist
     */
    public function reservieren(int $userId): string
    {
        return $this->gesperrt($userId, function () use ($userId) {
            $eintraege = $this->aktuelle($userId);

            if (count($eintraege) >= self::MAX) {
                throw new ActionException($this->ablehnung($eintraege), 429);
            }

            $kennung = (string) Str::uuid();
            $eintraege[$kennung] = $this->jetzt();
            $this->speichern($userId, $eintraege);

            return $kennung;
        });
    }

    public function freigeben(int $userId, string $kennung): void
    {
        $this->gesperrt($userId, function () use ($userId, $kennung) {
            $eintraege = $this->aktuelle($userId);
            unset($eintraege[$kennung]);
            $this->speichern($userId, $eintraege);
        });
    }

    /** Freie Plätze jetzt */
    public function frei(int $userId): int
    {
        return max(0, self::MAX - count($this->aktuelle($userId)));
    }

    /** «Kontingent: noch 7 von 10 in dieser Minute.» */
    public function hinweis(int $userId): string
    {
        return 'Kontingent: noch '.$this->frei($userId).' von '.self::MAX.' in dieser Minute.';
    }

    /**
     * «Kontingent erschöpft: 10 von 10 Produktbildern in der letzten Minute.
     *   In 12 Sekunden wird 1 Platz frei, in 48 Sekunden alle 10.»
     *
     * @param  array<string, float>  $eintraege
     */
    private function ablehnung(array $eintraege): string
    {
        $jetzt = $this->jetzt();
        $sekunden = array_map(fn (float $t) => max(1, (int) ceil($t + self::FENSTER - $jetzt)), array_values($eintraege));
        sort($sekunden);

        $erste = $sekunden[0];
        $dann = count(array_filter($sekunden, fn (int $s) => $s === $erste));
        $alle = end($sekunden);

        $text = 'Kontingent erschöpft: '.self::MAX.' von '.self::MAX.' Produktbildern in der letzten Minute. '
            ."In {$erste} Sekunden ".($dann === 1 ? 'wird 1 Platz' : "werden {$dann} Plätze").' frei';
        if ($alle > $erste) {
            $text .= ", in {$alle} Sekunden alle ".self::MAX;
        }

        return $text.'. Tipp: für mehrere gleiche Gegenstände ein Aufruf mit gegenstaende.';
    }

    /** @return array<string, float> Reservierungen im Fenster, älteste zuerst */
    private function aktuelle(int $userId): array
    {
        $grenze = $this->jetzt() - self::FENSTER;
        $eintraege = array_filter((array) Cache::get($this->schluessel($userId), []), fn ($t) => $t > $grenze);
        asort($eintraege);

        return $eintraege;
    }

    private function speichern(int $userId, array $eintraege): void
    {
        $eintraege === []
            ? Cache::forget($this->schluessel($userId))
            : Cache::put($this->schluessel($userId), $eintraege, self::FENSTER + 5);
    }

    private function gesperrt(int $userId, callable $arbeit): mixed
    {
        return Cache::lock($this->schluessel($userId).':sperre', 5)->block(5, $arbeit);
    }

    private function jetzt(): float
    {
        return (float) now()->format('U.u');
    }

    private function schluessel(int $userId): string
    {
        return 'mcp-foto-von-url:'.$userId;
    }
}
