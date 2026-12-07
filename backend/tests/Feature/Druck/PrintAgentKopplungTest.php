<?php

namespace Tests\Feature\Druck;

use App\Actions\Druck\DruckauftragErstellen;
use App\Actions\Druck\EtikettZiele;
use App\Http\Controllers\Api\PrintAgentController;
use App\Models\Item;
use App\Models\PrintAgent;
use App\Models\PrintJob;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Kopplung der druck-agent.exe: anmelden → Admin lässt zu → eigenes Token gilt.
 */
class PrintAgentKopplungTest extends TestCase
{
    private const TOKEN = 'exe-token-0123456789-0123456789-abcdefgh';

    protected function setUp(): void
    {
        parent::setUp();
        // Testanfragen gehen an «localhost»; der darf nicht als öffentlicher Hostname (APP_URL) gelten
        config(['app.url' => 'https://inventar.example.ch']);
    }

    private function pair(string $token = self::TOKEN, array $daten = [])
    {
        return $this->postJson('/api/print-agent/pair', $daten + [
            'token' => $token, 'name' => 'PETER-PC', 'drucker' => 'Brother PT-P710BT', 'version' => '2.0.0',
        ]);
    }

    private function agent(string $pfad, array $daten = [], string $token = self::TOKEN)
    {
        return $this->withToken($token)->postJson("/api/print-agent/{$pfad}", $daten);
    }

    private function zulassen(): PrintAgent
    {
        $this->pair()->assertOk();
        $agent = PrintAgent::mitToken(self::TOKEN);
        $this->actingAsRole('admin');
        $this->postJson("/api/print/agents/{$agent->id}/zulassen")->assertOk();

        return $agent->fresh();
    }

    public function test_neuer_agent_wartet_bis_ein_admin_ihn_zulaesst(): void
    {
        $this->pair()->assertOk()->assertJsonPath('data.kopplung', 'wartet');

        $agent = PrintAgent::sole();
        $this->assertSame(['PETER-PC', 'Brother PT-P710BT', '2.0.0'], [$agent->name, $agent->drucker, $agent->version]);
        // Nur der Hash wird gespeichert
        $this->assertSame(hash('sha256', self::TOKEN), $agent->token_hash);
        $this->assertArrayNotHasKey('token_hash', $agent->toArray());

        // Vor der Zulassung: nichts holen
        $item = Item::factory()->create();
        $user = User::factory()->create(['role' => 'editor']);
        app(DruckauftragErstellen::class)->handle($user, 'web', 'nur_qr', 24, app(EtikettZiele::class)->ausKennungen($user, ["I{$item->id}"])['gefunden']);
        $this->agent('heartbeat')->assertForbidden()->assertJsonPath('kopplung', 'wartet');
        $this->agent('jobs/claim')->assertForbidden();
        $this->assertSame(PrintJob::PENDING, PrintJob::sole()->status);

        // Der Admin sieht die Anfrage im Status, ein Editor nicht
        $this->actingAsRole('editor');
        $this->getJson('/api/print/status')->assertJsonCount(0, 'data.kopplungen');
        $this->actingAsRole('admin');
        $this->getJson('/api/print/status')->assertJsonPath('data.kopplungen.0.name', 'PETER-PC')
            ->assertJsonPath('data.kopplungen.0.drucker', 'Brother PT-P710BT')
            ->assertJsonPath('data.agent.online', false);

        $this->postJson("/api/print/agents/{$agent->id}/zulassen")->assertOk();

        $this->pair()->assertJsonPath('data.kopplung', 'zugelassen');
        $this->agent('heartbeat', ['druckerstatus' => 'bereit'])->assertOk();
        $this->agent('jobs/claim')->assertOk()->assertJsonPath('data.auftrag.id', PrintJob::sole()->id);
        $this->getJson('/api/print/status')->assertJsonPath('data.agent.online', true)
            ->assertJsonPath('data.agent.name', 'PETER-PC')
            ->assertJsonCount(0, 'data.kopplungen');
    }

    public function test_nur_admins_koppeln(): void
    {
        $this->pair();
        $agent = PrintAgent::sole();

        $this->actingAsRole('editor');
        $this->postJson("/api/print/agents/{$agent->id}/zulassen")->assertForbidden();
        $this->getJson('/api/print/agents')->assertForbidden();
        $this->assertNull($agent->fresh()->zugelassen_am);
    }

    public function test_abgelehnter_agent_bleibt_abgelehnt_und_erscheint_nicht_neu(): void
    {
        $this->pair();
        $agent = PrintAgent::sole();
        $this->actingAsRole('admin');
        $this->postJson("/api/print/agents/{$agent->id}/ablehnen")->assertOk();

        $this->pair()->assertJsonPath('data.kopplung', 'abgelehnt');
        $this->agent('heartbeat')->assertForbidden()->assertJsonPath('kopplung', 'abgelehnt');
        $this->assertSame(1, PrintAgent::count());
        $this->getJson('/api/print/status')->assertJsonCount(0, 'data.kopplungen');
    }

    public function test_entfernter_agent_muss_sich_neu_koppeln(): void
    {
        $agent = $this->zulassen();
        $this->deleteJson("/api/print/agents/{$agent->id}")->assertOk();

        $this->agent('heartbeat')->assertUnauthorized()->assertJsonPath('kopplung', 'unbekannt');
        $this->pair()->assertJsonPath('data.kopplung', 'wartet');
    }

    public function test_ein_anderes_token_ist_ein_anderer_agent(): void
    {
        $this->zulassen();

        // Gleicher PC-Name, anderes Token (z. B. jemand anderes im LAN): neue Anfrage, nicht zugelassen
        $fremd = str_repeat('x', 40);
        $this->pair($fremd)->assertJsonPath('data.kopplung', 'wartet');
        $this->agent('jobs/claim', token: $fremd)->assertForbidden();
        $this->assertSame(2, PrintAgent::count());
    }

    public function test_kopplung_nur_direkt_aus_dem_lan_und_begrenzt(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8']);
        $this->pair()->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.10.20'])->withHeaders(['X-Forwarded-For' => '203.0.113.7']);
        $this->pair()->assertForbidden();
        $this->assertSame(0, PrintAgent::count());

        $this->flushHeaders();
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.10.20']);
        $this->pair('kurz')->assertUnprocessable();

        for ($i = 0; $i < PrintAgentController::MAX_ANFRAGEN; $i++) {
            $this->pair(str_repeat((string) $i, 40))->assertOk();
        }
        $this->pair(str_repeat('z', 40))->assertStatus(429);
        $this->assertSame(PrintAgentController::MAX_ANFRAGEN, PrintAgent::count());
    }

    public function test_band_in_der_web_app_einstellen_wenn_der_treiber_es_nicht_meldet(): void
    {
        $agent = $this->zulassen();
        $user = User::factory()->create(['role' => 'editor']);
        $auftrag = fn (int $band) => app(DruckauftragErstellen::class)->handle($user, 'web', 'nur_qr', $band,
            app(EtikettZiele::class)->ausKennungen($user, ['I'.Item::factory()->create()->id])['gefunden'])['auftrag'];
        $vierundzwanzig = $auftrag(24);
        $zwoelf = $auftrag(12);

        $this->agent('heartbeat', ['bandbreite' => null])->assertJsonPath('data.bandbreite', null);

        $this->actingAsRole('editor');
        $this->patchJson("/api/print/agents/{$agent->id}/band", ['bandbreite' => 12])->assertOk()
            ->assertJsonPath('data.bandbreite', 12)->assertJsonPath('data.bandbreite_quelle', 'eingestellt');
        $this->patchJson("/api/print/agents/{$agent->id}/band", ['bandbreite' => 9])->assertUnprocessable();

        // Der Agent meldet kein Band: es gilt das eingestellte
        $this->agent('heartbeat')->assertJsonPath('data.bandbreite', 12);
        $this->agent('jobs/claim')->assertJsonPath('data.auftrag.id', $zwoelf->id);
        $this->agent('jobs/claim')->assertNoContent();
        $this->assertSame(PrintJob::PENDING, $vierundzwanzig->fresh()->status);

        // Meldet der Treiber ein Band, gilt das
        $this->agent('heartbeat', ['bandbreite' => 24]);
        $this->getJson('/api/print/status')->assertJsonPath('data.agent.bandbreite', 24)
            ->assertJsonPath('data.agent.bandbreite_quelle', 'drucker');

        $this->actingAsRole('viewer');
        $this->patchJson("/api/print/agents/{$agent->id}/band", ['bandbreite' => 24])->assertForbidden();
    }

    public function test_teststreifen_aus_dem_tray_menue(): void
    {
        $agent = $this->zulassen();
        $agent->update(['bandbreite_eingestellt' => 12]);

        $this->agent('test')->assertCreated();

        $auftrag = PrintJob::withCount('items')->sole();
        $this->assertSame(['agent', 12, 'test', 4], [$auftrag->quelle, $auftrag->bandbreite, $auftrag->vorlage, $auftrag->items_count]);
        $this->assertSame($agent->zugelassen_von, $auftrag->user_id);
    }

    public function test_alte_kopplungsanfragen_werden_aufgeraeumt(): void
    {
        $this->pair(str_repeat('a', 40));
        $this->zulassen();
        $this->travel(8)->days();

        Artisan::call('druckauftraege:prune');

        $this->assertSame(['PETER-PC'], PrintAgent::pluck('name')->all());
        $this->assertNotNull(PrintAgent::sole()->zugelassen_am);
    }
}
