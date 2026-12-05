<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class AuthTest extends TestCase
{
    public function test_ohne_anmeldung_gibt_es_401(): void
    {
        $this->getJson('/api/items')->assertUnauthorized();
        $this->getJson('/api/rooms')->assertUnauthorized();
    }

    public function test_login_mit_richtigem_passwort_liefert_token(): void
    {
        User::factory()->create(['username' => 'anna', 'password' => 'richtig123']);

        $response = $this->postJson('/api/login', ['username' => 'anna', 'password' => 'richtig123']);

        $response->assertOk()->assertJsonPath('success', true);
        $this->assertNotEmpty($response->json('data.token'));
    }

    public function test_login_mit_falschem_passwort_wird_abgelehnt(): void
    {
        User::factory()->create(['username' => 'anna', 'password' => 'richtig123']);

        $this->postJson('/api/login', ['username' => 'anna', 'password' => 'falsch'])
            ->assertStatus(401)
            ->assertJsonPath('success', false);
    }

    public function test_deaktivierter_benutzer_kann_sich_nicht_anmelden(): void
    {
        User::factory()->create(['username' => 'anna', 'password' => 'richtig123', 'active' => false]);

        $this->postJson('/api/login', ['username' => 'anna', 'password' => 'richtig123'])
            ->assertForbidden();
    }
}
