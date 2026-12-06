<?php

namespace Tests\Unit;

use App\Support\Bildabruf\HttpUebertragung;
use PHPUnit\Framework\TestCase;

class HttpUebertragungTest extends TestCase
{
    public function test_hostname_wird_auf_die_gepruefte_ip_festgenagelt(): void
    {
        $this->assertSame(
            [CURLOPT_RESOLVE => ['bilder.example.ch:443:93.184.216.34']],
            HttpUebertragung::festeIp('bilder.example.ch', 443, '93.184.216.34'),
        );
    }

    public function test_ipv6_steht_in_eckigen_klammern(): void
    {
        $this->assertSame(
            [CURLOPT_RESOLVE => ['bilder.example.ch:443:[2606:4700::1111]']],
            HttpUebertragung::festeIp('bilder.example.ch', 443, '2606:4700::1111'),
        );
    }

    public function test_ip_adresse_braucht_keine_aufloesung(): void
    {
        $this->assertSame([], HttpUebertragung::festeIp('93.184.216.34', 443, '93.184.216.34'));
    }
}
