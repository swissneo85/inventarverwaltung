<?php

namespace App\Support\Bildabruf;

use App\Actions\ActionException;

/**
 * Lädt ein Bild sicher aus dem Internet (der Server steht im Heimnetz):
 *
 * - nur https, nur Port 443, keine Zugangsdaten in der Adresse
 * - Hostname auflösen; sobald eine der Adressen nicht öffentlich ist → ablehnen
 * - Verbindung auf die geprüfte IP festnageln (kein DNS-Rebinding)
 * - Weiterleitungen selbst verfolgen und jede neue Adresse gleich prüfen, höchstens 3
 * - insgesamt höchstens 10 Sekunden und 10 MB
 *
 * Alle Fehler kommen als ActionException mit verständlicher deutscher Meldung.
 */
class BildVonUrl
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    public const TIMEOUT = 10.0;

    public const MAX_WEITERLEITUNGEN = 3;

    public function __construct(private Namensaufloesung $dns, private Uebertragung $uebertragung) {}

    /**
     * @return array{inhalt: string, content_type: ?string, url: string} url = Adresse nach Weiterleitungen
     *
     * @throws ActionException
     */
    public function laden(string $url): array
    {
        $ende = microtime(true) + self::TIMEOUT;

        for ($weiterleitungen = 0; ; $weiterleitungen++) {
            ['host' => $host, 'port' => $port] = $this->pruefeAdresse($url);
            $ip = $this->sichereIp($host);

            $rest = $ende - microtime(true);
            if ($rest <= 0) {
                throw $this->zeitUeberschritten();
            }

            $antwort = $this->uebertragung->abrufen($url, $host, $port, $ip, self::MAX_BYTES, $rest);

            match ($antwort->fehler) {
                null => null,
                'zu_gross' => throw new ActionException('Das Bild ist grösser als 10 MB und wurde nicht übernommen.', 422),
                'zeit' => throw $this->zeitUeberschritten(),
                'tls' => throw new ActionException("Die sichere Verbindung zu {$host} ist fehlgeschlagen (Zertifikat).", 422),
                default => throw new ActionException("Der Server {$host} ist nicht erreichbar.", 422),
            };

            if ($antwort->istWeiterleitung()) {
                if ($weiterleitungen >= self::MAX_WEITERLEITUNGEN) {
                    throw new ActionException('Zu viele Weiterleitungen (höchstens '.self::MAX_WEITERLEITUNGEN.'). Bitte die direkte Bild-Adresse angeben.', 422);
                }
                $ziel = $antwort->header('location');
                if ($ziel === null || trim($ziel) === '') {
                    throw new ActionException('Der Server leitet weiter, nennt aber kein Ziel.', 422);
                }
                $url = $this->absolut($url, trim($ziel));

                continue;
            }

            if ($antwort->status !== 200) {
                throw new ActionException(match ($antwort->status) {
                    401, 403 => "Der Server {$host} verweigert den Zugriff auf das Bild (Status {$antwort->status}).",
                    404, 410 => "Unter dieser Adresse gibt es kein Bild (Status {$antwort->status}).",
                    default => "Der Server {$host} antwortete mit Status {$antwort->status}.",
                }, 422);
            }

            if (strlen($antwort->inhalt) > self::MAX_BYTES) {
                throw new ActionException('Das Bild ist grösser als 10 MB und wurde nicht übernommen.', 422);
            }
            if ($antwort->inhalt === '') {
                throw new ActionException('Der Server hat eine leere Antwort geschickt.', 422);
            }

            return ['inhalt' => $antwort->inhalt, 'content_type' => $antwort->header('content-type'), 'url' => $url];
        }
    }

    /** @return array{host: string, port: int} */
    public function pruefeAdresse(string $url): array
    {
        if (strlen($url) > 2048) {
            throw new ActionException('Die Adresse ist zu lang.', 422);
        }

        $teile = parse_url($url);
        if ($teile === false || ! isset($teile['scheme'])) {
            throw new ActionException('Die Adresse ist ungültig. Erwartet wird eine direkte Bild-Adresse wie https://…/bild.jpg', 422);
        }
        if (strtolower($teile['scheme']) !== 'https') {
            throw new ActionException('Nur https-Adressen sind erlaubt.', 422);
        }
        if (! isset($teile['host'])) {
            throw new ActionException('Die Adresse ist ungültig. Erwartet wird eine direkte Bild-Adresse wie https://…/bild.jpg', 422);
        }
        if (isset($teile['user']) || isset($teile['pass'])) {
            throw new ActionException('Adressen mit Benutzername oder Passwort sind nicht erlaubt.', 422);
        }
        $port = $teile['port'] ?? 443;
        if ($port !== 443) {
            throw new ActionException('Nur der Standard-Port 443 ist erlaubt.', 422);
        }

        $host = strtolower(trim($teile['host'], '[]'));
        if ($host === '' || preg_match('/[^a-z0-9.\-:]/', $host)) {
            if (function_exists('idn_to_ascii') && ($ascii = idn_to_ascii($host)) && ! preg_match('/[^a-z0-9.\-]/', $ascii)) {
                $host = $ascii;
            } else {
                throw new ActionException('Der Servername in der Adresse ist ungültig.', 422);
            }
        }

        return ['host' => rtrim($host, '.'), 'port' => $port];
    }

    /** Eine geprüfte, öffentliche IP für den Host, sonst ActionException. */
    public function sichereIp(string $host): string
    {
        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->dns->aufloesen($host);

        if ($ips === []) {
            throw new ActionException("Der Server «{$host}» wurde nicht gefunden.", 422);
        }

        foreach ($ips as $ip) {
            if (! IpPruefung::oeffentlich($ip)) {
                throw new ActionException("Die Adresse «{$host}» zeigt auf ein internes oder reserviertes Netz ({$ip}). Aus Sicherheitsgründen werden nur Bilder aus dem öffentlichen Internet geladen.", 422);
            }
        }

        // IPv4 bevorzugen (der Container hat nicht unbedingt IPv6)
        foreach ($ips as $ip) {
            if (! str_contains($ip, ':')) {
                return $ip;
            }
        }

        return $ips[0];
    }

    /** Ziel einer Weiterleitung als vollständige Adresse (absolut, //host, /pfad oder relativ). */
    private function absolut(string $basis, string $ziel): string
    {
        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $ziel)) {
            return $ziel;
        }

        $b = parse_url($basis);
        $wurzel = 'https://'.(str_contains($b['host'], ':') ? "[{$b['host']}]" : $b['host']);

        if (str_starts_with($ziel, '//')) {
            return 'https:'.$ziel;
        }
        if (str_starts_with($ziel, '/')) {
            return $wurzel.$ziel;
        }

        $pfad = $b['path'] ?? '/';
        $ordner = substr($pfad, 0, strrpos($pfad, '/') + 1) ?: '/';

        return $wurzel.$ordner.$ziel;
    }

    private function zeitUeberschritten(): ActionException
    {
        return new ActionException('Zeitüberschreitung: Das Bild kam nicht innerhalb von 10 Sekunden.', 422);
    }
}
