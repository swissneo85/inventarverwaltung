<?php

namespace App\Support\Bildabruf;

/**
 * Eine einzelne HTTPS-Anfrage ohne Weiterleitungen, fest auf eine geprüfte IP.
 * Produktion: HttpUebertragung (Laravel-HTTP-Client, in Tests mit Http::fake()).
 */
interface Uebertragung
{
    /**
     * @param  string  $url  vollständige https-Adresse
     * @param  string  $host  Hostname aus der Adresse (für SNI/Zertifikat)
     * @param  string  $ip  geprüfte IP, auf die die Verbindung festgenagelt wird
     * @param  int  $maxBytes  Download abbrechen, sobald mehr ankommt
     * @param  float  $timeout  Sekunden für die ganze Anfrage
     */
    public function abrufen(string $url, string $host, int $port, string $ip, int $maxBytes, float $timeout): AbrufAntwort;
}
