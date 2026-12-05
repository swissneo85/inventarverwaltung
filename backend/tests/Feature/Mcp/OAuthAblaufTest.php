<?php

namespace Tests\Feature\Mcp;

use App\Models\Room;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Der ganze Ablauf, wie ihn claude.ai durchläuft:
 * Discovery → Client-Registrierung (DCR) → Login → Freigabe → Token (PKCE) → MCP-Aufruf → Refresh.
 */
class OAuthAblaufTest extends McpTestCase
{
    private const REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

    public function test_ganzer_ablauf_von_der_registrierung_bis_zum_werkzeugaufruf(): void
    {
        User::factory()->create(['username' => 'peter', 'password' => 'geheim123', 'role' => 'admin']);
        Room::factory()->create(['name' => 'Keller']);

        // 1. Ohne Token: 401 mit Verweis auf die Metadaten
        $this->postJson(self::MCP.'/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->assertUnauthorized();

        // 2. Registrierung
        $clientId = $this->postJson(self::MCP.'/oauth/register', [
            'client_name' => 'Claude',
            'redirect_uris' => [self::REDIRECT],
        ])->assertCreated()->json('client_id');

        // 3. Freigabe anfragen, ohne Anmeldung → Login-Seite
        $verifier = Str::random(64);
        $authorizeUrl = self::MCP.'/oauth/authorize?'.http_build_query([
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'response_type' => 'code',
            'scope' => 'mcp:use',
            'state' => 'zustand-123',
            'code_challenge' => $this->challenge($verifier),
            'code_challenge_method' => 'S256',
        ]);
        $this->get($authorizeUrl)->assertRedirect(self::MCP.'/oauth/login');

        // 4. Login, danach zurück zur Freigabe
        $zurueck = $this->post(self::MCP.'/oauth/login', ['username' => 'peter', 'password' => 'geheim123'])
            ->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith(self::MCP.'/oauth/authorize?', $zurueck);

        // 5. Freigabeseite
        $page = $this->get($zurueck)->assertOk()->assertSee('Zugriff erlauben?')->assertSee('Claude');
        preg_match('/name="auth_token" value="([^"]+)"/', $page->getContent(), $m);

        // 6. Erlauben → Weiterleitung zu claude.ai mit Code
        $redirect = $this->post(self::MCP.'/oauth/authorize', [
            'state' => '', 'client_id' => $clientId, 'auth_token' => $m[1],
        ])->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith(self::REDIRECT.'?', $redirect);
        parse_str(parse_url($redirect, PHP_URL_QUERY), $query);
        $this->assertSame('zustand-123', $query['state']);

        // 7. Code gegen Token tauschen (form-urlencoded, PKCE, ohne Secret)
        $tokens = $this->post(self::MCP.'/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT,
            'code_verifier' => $verifier,
            'code' => $query['code'],
        ])->assertOk()->json();

        $this->assertNotEmpty($tokens['access_token']);
        $this->assertNotEmpty($tokens['refresh_token']);

        // 8. MCP-Aufruf mit dem Token
        $this->app['auth']->forgetGuards();
        $this->postJson(self::MCP.'/mcp', [
            'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call',
            'params' => ['name' => 'raeume-auflisten', 'arguments' => []],
        ], ['Authorization' => 'Bearer '.$tokens['access_token']])
            ->assertOk()
            ->assertSee('Keller');

        // 9. Refresh-Token wird rotiert, der alte gilt danach nicht mehr
        $neu = $this->post(self::MCP.'/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $tokens['refresh_token'],
        ])->assertOk()->json();

        $this->assertNotSame($tokens['refresh_token'], $neu['refresh_token']);

        $this->post(self::MCP.'/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $tokens['refresh_token'],
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_falscher_code_verifier_wird_abgelehnt(): void
    {
        $user = User::factory()->create();
        $clientId = $this->postJson(self::MCP.'/oauth/register', [
            'client_name' => 'Claude', 'redirect_uris' => [self::REDIRECT],
        ])->json('client_id');

        $this->actingAs($user, 'web');
        $authorizeUrl = self::MCP.'/oauth/authorize?'.http_build_query([
            'client_id' => $clientId, 'redirect_uri' => self::REDIRECT, 'response_type' => 'code',
            'scope' => 'mcp:use', 'state' => 's', 'code_challenge' => $this->challenge(Str::random(64)),
            'code_challenge_method' => 'S256',
        ]);
        $page = $this->get($authorizeUrl)->assertOk();
        preg_match('/name="auth_token" value="([^"]+)"/', $page->getContent(), $m);
        $redirect = $this->post(self::MCP.'/oauth/authorize', ['state' => '', 'client_id' => $clientId, 'auth_token' => $m[1]])
            ->headers->get('Location');
        parse_str(parse_url($redirect, PHP_URL_QUERY), $query);

        $this->post(self::MCP.'/oauth/token', [
            'grant_type' => 'authorization_code', 'client_id' => $clientId, 'redirect_uri' => self::REDIRECT,
            'code_verifier' => Str::random(64), 'code' => $query['code'],
        ])->assertStatus(400);
    }

    private function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }
}
