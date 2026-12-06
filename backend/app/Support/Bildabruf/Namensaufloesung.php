<?php

namespace App\Support\Bildabruf;

/**
 * Löst einen Hostnamen in alle IPv4- und IPv6-Adressen auf.
 * Eigene Klasse, damit Tests die Auflösung ersetzen können.
 */
class Namensaufloesung
{
    /** @return list<string> */
    public function aufloesen(string $host): array
    {
        $eintraege = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];

        $ips = [];
        foreach ($eintraege as $e) {
            if (isset($e['ip'])) {
                $ips[] = $e['ip'];
            } elseif (isset($e['ipv6'])) {
                $ips[] = $e['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }
}
