<?php

namespace App\Support\Bildabruf;

/**
 * Darf der Server diese IP-Adresse aus dem Internet abrufen?
 *
 * Gesperrt sind alle Adressen, die nicht ins öffentliche Internet zeigen:
 * privat, loopback, link-local, multicast, CGNAT, Dokumentations- und
 * reservierte Netze (IPv4 und IPv6). Bei IPv6 ist nur Global Unicast
 * (2000::/3) erlaubt; damit fallen auch ::1, ::, IPv4-mapped (::ffff:…),
 * fc00::/7, fe80::/10 und ff00::/8 weg.
 */
class IpPruefung
{
    private const GESPERRT = [
        // IPv4
        '0.0.0.0/8',        // «dieses Netz»
        '10.0.0.0/8',       // privat
        '100.64.0.0/10',    // CGNAT
        '127.0.0.0/8',      // loopback
        '169.254.0.0/16',   // link-local (u. a. Cloud-Metadaten)
        '172.16.0.0/12',    // privat
        '192.0.0.0/24',     // IETF-Protokoll
        '192.0.2.0/24',     // Dokumentation
        '192.88.99.0/24',   // 6to4-Relay
        '192.168.0.0/16',   // privat
        '198.18.0.0/15',    // Benchmark
        '198.51.100.0/24',  // Dokumentation
        '203.0.113.0/24',   // Dokumentation
        '224.0.0.0/4',      // multicast
        '240.0.0.0/4',      // reserviert, inkl. 255.255.255.255
        // IPv6 innerhalb von 2000::/3
        '2001::/23',        // IETF-Protokoll (u. a. Teredo)
        '2001:db8::/32',    // Dokumentation
        '2002::/16',        // 6to4 (kann IPv4-Adressen einbetten)
    ];

    public static function oeffentlich(string $ip): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }

        if (strlen($bin) === 16 && ! self::imNetz($bin, '2000::/3')) {
            return false;
        }

        foreach (self::GESPERRT as $netz) {
            if (self::imNetz($bin, $netz)) {
                return false;
            }
        }

        return true;
    }

    private static function imNetz(string $bin, string $cidr): bool
    {
        [$netz, $laenge] = explode('/', $cidr);
        $netzBin = inet_pton($netz);
        if (strlen($netzBin) !== strlen($bin)) {
            return false;
        }

        $laenge = (int) $laenge;
        $bytes = intdiv($laenge, 8);
        if (substr($bin, 0, $bytes) !== substr($netzBin, 0, $bytes)) {
            return false;
        }

        $bits = $laenge % 8;
        if ($bits === 0) {
            return true;
        }

        $maske = (0xFF << (8 - $bits)) & 0xFF;

        return (ord($bin[$bytes]) & $maske) === (ord($netzBin[$bytes]) & $maske);
    }
}
