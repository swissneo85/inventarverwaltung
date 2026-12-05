<?php

namespace Tests\Feature\Mcp;

use App\Models\LoginLog;
use App\Models\User;
use Laravel\Passport\Passport;

/**
 * Schritt 4: Trennung der Hosts, Discovery-Metadaten, Login-Seite.
 */
class McpHostTest extends McpTestCase
{
    public function test_mcp_ohne_token_liefert_401_mit_www_authenticate(): void
    {
        $response = $this->postJson(self::MCP.'/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']);

        $response->assertUnauthorized();
        $this->assertSame(
            'Bearer realm="mcp", resource_metadata="'.self::MCP.'/.well-known/oauth-protected-resource/mcp"',
            $response->headers->get('WWW-Authenticate'),
        );
    }

    public function test_mcp_ohne_token_liefert_401_auch_bei_accept_beliebig(): void
    {
        $response = $this->call('POST', self::MCP.'/mcp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => '*/*',
        ], '{"jsonrpc":"2.0","id":1,"method":"ping"}');

        $response->assertUnauthorized();
        $this->assertStringContainsString('resource_metadata=', (string) $response->headers->get('WWW-Authenticate'));
    }

    public function test_protected_resource_metadata_nennt_genau_mcp_url_mcp(): void
    {
        $this->getJson(self::MCP.'/.well-known/oauth-protected-resource/mcp')
            ->assertOk()
            ->assertJsonPath('resource', self::MCP.'/mcp')
            ->assertJsonPath('authorization_servers', [self::MCP])
            ->assertJsonPath('scopes_supported', ['mcp:use']);
    }

    public function test_authorization_server_metadata_zeigt_auf_den_mcp_host(): void
    {
        $this->getJson(self::MCP.'/.well-known/oauth-authorization-server')
            ->assertOk()
            ->assertJsonPath('issuer', self::MCP)
            ->assertJsonPath('authorization_endpoint', self::MCP.'/oauth/authorize')
            ->assertJsonPath('token_endpoint', self::MCP.'/oauth/token')
            ->assertJsonPath('registration_endpoint', self::MCP.'/oauth/register')
            ->assertJsonPath('code_challenge_methods_supported', ['S256']);
    }

    public function test_erzeugte_adressen_sind_https_wenn_mcp_url_https_ist(): void
    {
        config(['mcp.url' => 'https://inventar-mcp.test']);

        $this->getJson('http://inventar-mcp.test/.well-known/oauth-protected-resource/mcp')
            ->assertJsonPath('resource', 'https://inventar-mcp.test/mcp');
    }

    public function test_auf_dem_mcp_host_gibt_es_sonst_nichts(): void
    {
        $this->getJson(self::MCP.'/api/version')->assertNotFound();
        $this->postJson(self::MCP.'/api/login', ['username' => 'x', 'password' => 'y'])->assertNotFound();
        $this->get(self::MCP.'/')->assertNotFound();
        $this->get(self::MCP.'/health')->assertNotFound();
        $this->get(self::MCP.'/up')->assertNotFound();
    }

    public function test_auf_dem_app_host_gibt_es_kein_mcp_und_kein_oauth(): void
    {
        $this->postJson('http://localhost/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertNotFound();
        $this->get('http://localhost/oauth/login')->assertNotFound();
        $this->get('http://localhost/oauth/authorize')->assertNotFound();
        $this->postJson('http://localhost/oauth/register', [])->assertNotFound();
        $this->getJson('http://localhost/.well-known/oauth-protected-resource/mcp')->assertNotFound();

        // Die App selbst läuft weiter
        $this->getJson('http://localhost/api/version')->assertOk();
    }

    public function test_dcr_erlaubt_claude_und_lehnt_fremde_redirects_ab(): void
    {
        $this->postJson(self::MCP.'/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ])->assertCreated()->assertJsonPath('token_endpoint_auth_method', 'none');

        $this->postJson(self::MCP.'/oauth/register', [
            'client_name' => 'Böse',
            'redirect_uris' => ['https://evil.example/callback'],
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
    }

    public function test_login_seite_wird_angezeigt(): void
    {
        $this->get(self::MCP.'/oauth/login')
            ->assertOk()
            ->assertSee('Benutzername')
            ->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_login_mit_falschem_passwort_wird_protokolliert(): void
    {
        User::factory()->create(['username' => 'anna', 'password' => 'richtig123']);

        $this->from(self::MCP.'/oauth/login')
            ->post(self::MCP.'/oauth/login', ['username' => 'anna', 'password' => 'falsch'])
            ->assertRedirect(self::MCP.'/oauth/login')
            ->assertSessionHasErrors(['username' => 'Ungültige Anmeldedaten']);

        $this->assertGuest('web');
        $this->assertSame(1, LoginLog::where('success', false)->count());
    }

    public function test_deaktivierter_benutzer_kann_sich_nicht_anmelden(): void
    {
        User::factory()->create(['username' => 'anna', 'password' => 'richtig123', 'active' => false]);

        $this->post(self::MCP.'/oauth/login', ['username' => 'anna', 'password' => 'richtig123'])
            ->assertSessionHasErrors(['username' => 'Account ist deaktiviert']);

        $this->assertGuest('web');
    }

    public function test_login_sperrt_nach_zu_vielen_fehlversuchen(): void
    {
        User::factory()->create(['username' => 'anna', 'password' => 'richtig123']);

        for ($i = 0; $i < 10; $i++) {
            LoginLog::logFailure('anna', '127.0.0.1', 'test');
        }

        $this->post(self::MCP.'/oauth/login', ['username' => 'anna', 'password' => 'richtig123'])
            ->assertSessionHasErrors('username');

        $this->assertGuest('web');
    }

    public function test_login_mit_richtigem_passwort_meldet_an(): void
    {
        $user = User::factory()->create(['username' => 'anna', 'password' => 'richtig123']);

        $this->post(self::MCP.'/oauth/login', ['username' => 'anna', 'password' => 'richtig123'])
            ->assertRedirect(self::MCP.'/oauth/login');

        $this->assertAuthenticatedAs($user, 'web');
        $this->assertSame(1, LoginLog::where('success', true)->count());
    }

    public function test_freigabeseite_leitet_ohne_anmeldung_zum_login(): void
    {
        $client = app(\Laravel\Passport\ClientRepository::class)->createAuthorizationCodeGrantClient(
            'Claude', ['https://claude.ai/api/mcp/auth_callback'], confidential: false,
        );

        $this->get(self::MCP.'/oauth/authorize?'.http_build_query([
            'client_id' => $client->id,
            'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
            'response_type' => 'code',
            'scope' => 'mcp:use',
            'state' => 'abc',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 64), true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]))->assertRedirect(self::MCP.'/oauth/login');
    }

    public function test_deaktivierter_benutzer_mit_gueltigem_token_wird_abgewiesen(): void
    {
        Passport::actingAs($this->mcpUser('editor', ['active' => false]), ['mcp:use'], 'api');

        $this->postJson(self::MCP.'/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])
            ->assertForbidden();
    }

    public function test_api_der_app_funktioniert_weiter_mit_sanctum(): void
    {
        $this->actingAsRole('viewer');

        $this->getJson('/api/rooms')->assertOk();
    }
}
