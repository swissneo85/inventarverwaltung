<?php

namespace App\Support\Bildabruf;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * HTTPS-Abruf über den Laravel-HTTP-Client (Guzzle mit curl), damit Tests ihn
 * mit Http::fake() ersetzen können:
 *
 * - nur https (protocols), keine automatischen Weiterleitungen (die prüft BildVonUrl selbst)
 * - Verbindung per CURLOPT_RESOLVE auf die geprüfte IP festgenagelt (kein DNS-Rebinding)
 * - kein Proxy, auch nicht aus Umgebungsvariablen
 * - Abbruch, sobald Content-Length oder die empfangenen Bytes die Grenze überschreiten (on_headers, progress)
 * - Zertifikat wird geprüft
 */
class HttpUebertragung implements Uebertragung
{
    public function abrufen(string $url, string $host, int $port, string $ip, int $maxBytes, float $timeout): AbrufAntwort
    {
        $zuGross = false;

        try {
            $antwort = Http::withOptions([
                'allow_redirects' => false,
                'http_errors' => false,
                'protocols' => ['https'],
                'verify' => true,
                'proxy' => ['no' => ['*']],
                'timeout' => $timeout,
                'connect_timeout' => min($timeout, 5),
                // Keine Kompression anfordern: die gezählten Bytes sind dann die Bild-Bytes
                'decode_content' => false,
                'on_headers' => function (ResponseInterface $r) use ($maxBytes, &$zuGross) {
                    if ((int) $r->getHeaderLine('Content-Length') > $maxBytes) {
                        $zuGross = true;
                        throw new \RuntimeException('Content-Length über der Grössengrenze');
                    }
                },
                // true bricht die Übertragung sofort ab
                'progress' => function (int $gesamt, int $empfangen) use ($maxBytes, &$zuGross): bool {
                    if ($gesamt > $maxBytes || $empfangen > $maxBytes) {
                        $zuGross = true;
                    }

                    return $zuGross;
                },
                'curl' => self::festeIp($host, $port, $ip),
            ])->withHeaders([
                'User-Agent' => 'Mozilla/5.0 (compatible; Inventarverwaltung-Bildabruf/1.0)',
                'Accept' => 'image/jpeg,image/png,image/webp,image/gif;q=0.9,*/*;q=0.1',
            ])->get($url);
        } catch (Throwable $e) {
            if ($zuGross) {
                return new AbrufAntwort(0, [], '', 'zu_gross');
            }

            $nummer = preg_match('/cURL error (\d+)/', $e->getMessage(), $m) ? (int) $m[1] : 0;
            Log::info('Bildabruf fehlgeschlagen', ['host' => $host, 'ip' => $ip, 'curl' => $nummer, 'meldung' => $e->getMessage()]);

            return new AbrufAntwort(0, [], '', match (true) {
                $nummer === 28 => 'zeit', // CURLE_OPERATION_TIMEDOUT
                // SSL_CONNECT_ERROR, PEER_FAILED_VERIFICATION, SSL_CERTPROBLEM, SSL_CIPHER, SSL_CACERT(_BADFILE)
                in_array($nummer, [35, 51, 58, 59, 60, 77], true) => 'tls',
                default => 'verbindung',
            });
        }

        $header = [];
        foreach ($antwort->headers() as $name => $werte) {
            $header[strtolower($name)] = is_array($werte) ? (string) ($werte[0] ?? '') : (string) $werte;
        }

        // Auch mit Http::fake() (dort greifen on_headers und progress nicht) die Grenze prüfen.
        $inhalt = $antwort->body();
        if ($zuGross || (int) ($header['content-length'] ?? 0) > $maxBytes || strlen($inhalt) > $maxBytes) {
            return new AbrufAntwort($antwort->status(), $header, '', 'zu_gross');
        }

        return new AbrufAntwort($antwort->status(), $header, $inhalt);
    }

    /** curl-Option, die den Host auf die geprüfte IP festnagelt (bei einer IP-Adresse nicht nötig). */
    public static function festeIp(string $host, int $port, string $ip): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [];
        }

        $ziel = str_contains($ip, ':') ? "[{$ip}]" : $ip;

        return [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ziel}"]];
    }
}
