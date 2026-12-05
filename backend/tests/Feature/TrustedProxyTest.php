<?php

namespace Tests\Feature;

use App\Models\LoginLog;
use App\Models\User;
use Tests\TestCase;

/**
 * Nur dem NPM (192.168.10.5) wird X-Forwarded-For geglaubt.
 */
class TrustedProxyTest extends TestCase
{
    private function loginVon(string $remoteAddr): string
    {
        User::factory()->create(['username' => 'anna', 'password' => 'richtig123']);

        $this->withServerVariables(['REMOTE_ADDR' => $remoteAddr])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.7', 'X-Forwarded-Proto' => 'https'])
            ->postJson('/api/login', ['username' => 'anna', 'password' => 'falsch']);

        return LoginLog::latest('id')->value('ip_address');
    }

    public function test_hinter_dem_npm_zaehlt_die_echte_client_ip(): void
    {
        $this->assertSame('203.0.113.7', $this->loginVon('192.168.10.5'));
    }

    public function test_anderen_absendern_wird_x_forwarded_for_nicht_geglaubt(): void
    {
        $this->assertSame('192.168.10.99', $this->loginVon('192.168.10.99'));
    }
}
