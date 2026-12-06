<?php

namespace App\Support\Bildabruf;

use Illuminate\Support\Facades\Log;

/**
 * HTTPS-Abruf mit curl:
 * - nur https, keine automatischen Weiterleitungen (die prüft BildVonUrl selbst)
 * - Verbindung per CURLOPT_RESOLVE auf die geprüfte IP festgenagelt (kein DNS-Rebinding)
 * - kein Proxy aus Umgebungsvariablen
 * - Abbruch, sobald Content-Length oder die empfangenen Bytes die Grenze überschreiten
 * - Zertifikat wird geprüft
 */
class CurlUebertragung implements Uebertragung
{
    public function abrufen(string $url, string $host, int $port, string $ip, int $maxBytes, float $timeout): AbrufAntwort
    {
        $status = 0;
        $header = [];
        $inhalt = '';
        $zuGross = false;

        $ch = curl_init();
        $optionen = [
            CURLOPT_URL => $url,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT_MS => max(1, (int) ($timeout * 1000)),
            CURLOPT_CONNECTTIMEOUT_MS => max(1, (int) (min($timeout, 5) * 1000)),
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; Inventarverwaltung-Bildabruf/1.0)',
            CURLOPT_HTTPHEADER => ['Accept: image/jpeg,image/png,image/webp,image/gif;q=0.9,*/*;q=0.1'],
            CURLOPT_HEADERFUNCTION => function ($ch, string $zeile) use (&$status, &$header, &$zuGross, $maxBytes): int {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $zeile, $m)) {
                    $status = (int) $m[1];
                    $header = [];
                } elseif (str_contains($zeile, ':')) {
                    [$name, $wert] = explode(':', $zeile, 2);
                    $header[strtolower(trim($name))] = trim($wert);
                    if (strtolower(trim($name)) === 'content-length' && (int) trim($wert) > $maxBytes) {
                        $zuGross = true;

                        return 0; // Abbruch
                    }
                }

                return strlen($zeile);
            },
            CURLOPT_WRITEFUNCTION => function ($ch, string $daten) use (&$inhalt, &$zuGross, $maxBytes): int {
                if (strlen($inhalt) + strlen($daten) > $maxBytes) {
                    $zuGross = true;

                    return 0; // Abbruch
                }
                $inhalt .= $daten;

                return strlen($daten);
            },
        ];

        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $optionen[CURLOPT_PROTOCOLS_STR] = 'https';
            $optionen[CURLOPT_REDIR_PROTOCOLS_STR] = 'https';
        } else {
            $optionen[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            $optionen[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
        }

        // Bei einem Namen die Auflösung durch curl verhindern: fest auf die geprüfte IP.
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            $ziel = str_contains($ip, ':') ? "[{$ip}]" : $ip;
            $optionen[CURLOPT_RESOLVE] = ["{$host}:{$port}:{$ziel}"];
        }

        curl_setopt_array($ch, $optionen);
        $ok = curl_exec($ch);
        $nummer = curl_errno($ch);
        $meldung = curl_error($ch);
        unset($ch);

        if ($zuGross) {
            return new AbrufAntwort($status, $header, '', 'zu_gross');
        }

        if ($ok === false || $nummer !== 0) {
            Log::info('Bildabruf fehlgeschlagen', ['host' => $host, 'ip' => $ip, 'curl' => $nummer, 'meldung' => $meldung]);

            $fehler = match (true) {
                $nummer === 28 => 'zeit', // CURLE_OPERATION_TIMEDOUT
                // SSL_CONNECT_ERROR, PEER_FAILED_VERIFICATION, SSL_CERTPROBLEM, SSL_CIPHER, SSL_CACERT(_BADFILE)
                in_array($nummer, [35, 51, 58, 59, 60, 77], true) => 'tls',
                default => 'verbindung',
            };

            return new AbrufAntwort($status, $header, '', $fehler);
        }

        return new AbrufAntwort($status, $header, $inhalt);
    }
}
