<?php

namespace Tests\Unit;

use App\Support\Bildabruf\IpPruefung;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IpPruefungTest extends TestCase
{
    public static function gesperrt(): array
    {
        return array_map(fn ($ip) => [$ip], [
            '127.0.0.1', '127.255.255.254', '10.0.0.5', '172.16.0.1', '172.31.255.255', '192.168.1.10',
            '169.254.169.254', '100.64.0.1', '0.0.0.0', '224.0.0.1', '239.255.255.250', '240.0.0.1',
            '255.255.255.255', '192.0.2.1', '198.18.0.1',
            '::1', '::', '::ffff:127.0.0.1', '::ffff:192.168.1.1', 'fe80::1', 'fc00::1', 'fd12:3456::1',
            'ff02::1', '2001:db8::1', '2002:c0a8:0101::1', '2001:0:4136:e378::1', '64:ff9b::7f00:1',
            'kein-ip', '',
        ]);
    }

    public static function oeffentlich(): array
    {
        return array_map(fn ($ip) => [$ip], [
            '8.8.8.8', '1.1.1.1', '172.32.0.1', '172.15.255.255', '192.169.0.1', '100.128.0.1',
            '2606:4700:4700::1111', '2a00:1450:4001::200e',
        ]);
    }

    #[DataProvider('gesperrt')]
    public function test_gesperrte_adressen(string $ip): void
    {
        $this->assertFalse(IpPruefung::oeffentlich($ip), $ip);
    }

    #[DataProvider('oeffentlich')]
    public function test_oeffentliche_adressen(string $ip): void
    {
        $this->assertTrue(IpPruefung::oeffentlich($ip), $ip);
    }
}
