<?php

namespace Tests\Feature\Druck;

use App\Actions\Druck\AgentAuftraege;
use App\Actions\Druck\DruckauftragErstellen;
use App\Actions\Druck\EtikettZiele;
use App\Models\Box;
use App\Models\Item;
use App\Models\PrintAgent;
use App\Models\PrintJob;
use App\Models\Room;
use App\Models\User;
use Tests\TestCase;

class PrintAgentApiTest extends TestCase
{
    private const TOKEN = 'test-token-0123456789-0123456789-abcdef';

    private PrintAgent $pc;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://inventar.example.ch']);

        // Zugelassener Agent mit eigenem Token (Kopplung siehe PrintAgentKopplungTest)
        $this->pc = PrintAgent::create(['name' => 'PC-Test', 'token_hash' => PrintAgent::hash(self::TOKEN), 'zugelassen_am' => now()]);
    }

    /** POST an die Agent-API mit Token und Agent-Namen. */
    private function agent(string $pfad, array $daten = [], ?string $token = self::TOKEN)
    {
        return $this->withToken((string) $token)->postJson("/api/print-agent/{$pfad}", $daten + ['name' => 'PC-Test']);
    }

    /** Auftrag mit den Zielen anlegen, wie es die Web-App tut. */
    private function auftrag(array $ziele, int $band = 24, string $vorlage = 'qr_kennung'): PrintJob
    {
        $user = User::factory()->create(['role' => 'editor']);
        $eintraege = array_map(fn ($z) => ['art' => $z[0], 'id' => $z[1]->id], $ziele);

        return app(DruckauftragErstellen::class)->handle(
            $user, 'web', $vorlage, $band, app(EtikettZiele::class)->ausEintraegen($user, $eintraege),
        )['auftrag'];
    }

    public function test_ohne_oder_mit_falschem_token_abgelehnt(): void
    {
        $this->agent('heartbeat', token: '')->assertUnauthorized();
        $this->agent('heartbeat', token: 'falsch')->assertUnauthorized()->assertJsonPath('kopplung', 'unbekannt');
        $this->assertNull($this->pc->fresh()->last_seen_at);
    }

    public function test_nur_aus_dem_lan(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8']);
        $this->agent('heartbeat')->assertForbidden();

        $this->withServerVariables(['REMOTE_ADDR' => '192.168.10.50']);
        $this->agent('heartbeat')->assertOk();
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function proxyHeader(): array
    {
        return [
            'X-Forwarded-For (NPM)' => ['X-Forwarded-For', '203.0.113.7'],
            'X-Forwarded-For mit LAN-IP' => ['X-Forwarded-For', '192.168.10.20'],
            'X-Real-IP' => ['X-Real-IP', '203.0.113.7'],
            'Forwarded (RFC 7239)' => ['Forwarded', 'for=203.0.113.7;proto=https'],
            'X-Forwarded-Proto' => ['X-Forwarded-Proto', 'https'],
            'X-Forwarded-Host' => ['X-Forwarded-Host', '192.168.10.7:8080'],
            'Via' => ['Via', '1.1 proxy'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('proxyHeader')]
    public function test_anfragen_ueber_einen_proxy_werden_abgewiesen(string $header, string $wert): void
    {
        // Direkt aus dem LAN und mit gültigem Token – nur der Proxy-Header ist dabei
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.10.20'])
            ->withHeaders([$header => $wert]);

        $this->agent('heartbeat')->assertForbidden()->assertJsonPath('message', "Nur direkte Anfragen aus dem LAN (Header {$header}).");
        $this->agent('jobs/claim')->assertForbidden();
        $this->assertNull($this->pc->fresh()->last_seen_at);
    }

    public function test_anfrage_vom_reverse_proxy_selbst_wird_abgewiesen(): void
    {
        // NPM (192.168.10.5) liegt im LAN-Bereich, zählt aber nie als direkte Anfrage
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.10.5']);

        $this->agent('heartbeat')->assertForbidden()->assertJsonPath('message', 'Nur direkte Anfragen aus dem LAN (Anfrage vom Reverse-Proxy).');
    }

    public function test_oeffentliche_hostnamen_werden_abgewiesen(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.10.20'])->withToken(self::TOKEN);
        $post = fn (string $basis) => $this->postJson("{$basis}/api/print-agent/heartbeat", ['name' => 'PC-Test']);

        // Öffentliche App-Domain (auch mit Port, andere Schreibweise)
        $post('http://inventar.example.ch')->assertForbidden()
            ->assertJsonPath('message', 'Nur direkte Anfragen aus dem LAN (öffentlicher Hostname).');
        $post('http://INVENTAR.example.ch:443')->assertForbidden();

        // MCP-Host: dort gibt es /api gar nicht (McpHost), der Agent-Schutz käme danach
        $post(rtrim((string) config('mcp.url'), '/'))->assertNotFound();

        // Direkt an die IP der VM: ok
        $post('http://192.168.10.7:8080')->assertOk();
        $this->assertNotNull($this->pc->fresh()->last_seen_at);
    }

    public function test_allowlist_prueft_die_echte_verbindungs_ip(): void
    {
        // Laravel vertraut dem NPM und nähme sonst die IP aus X-Forwarded-For; das darf nicht reichen
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7']);

        $this->agent('heartbeat')->assertForbidden()->assertJsonPath('message', 'Zugriff nur aus dem lokalen Netz.');
    }

    public function test_heartbeat_speichert_band_und_status(): void
    {
        $this->agent('heartbeat', ['bandbreite' => 12, 'druckerstatus' => 'bereit', 'version' => '1.0.0'])
            ->assertOk()->assertJsonPath('data.offen', 0);

        $agent = PrintAgent::sole();
        $this->assertSame(12, $agent->bandbreite);
        $this->assertSame('bereit', $agent->druckerstatus);
        $this->assertTrue($agent->istOnline());
    }

    public function test_claim_holt_aeltesten_auftrag_mit_pngs(): void
    {
        $erster = $this->auftrag([['item', Item::factory()->create()], ['box', Box::factory()->create()]]);
        $zweiter = $this->auftrag([['room', Room::factory()->create()]]);

        $res = $this->agent('jobs/claim')->assertOk();
        $res->assertJsonPath('data.auftrag.id', $erster->id)
            ->assertJsonPath('data.auftrag.schnitt', 'kette')
            ->assertJsonPath('data.auftrag.versuch', 1)
            ->assertJsonCount(2, 'data.auftrag.etiketten');
        $this->assertStringStartsWith("\x89PNG", base64_decode($res->json('data.auftrag.etiketten.0.png_base64')));

        $this->assertSame('printing', $erster->fresh()->status);
        $this->assertSame('pending', $zweiter->fresh()->status);

        $this->agent('jobs/claim')->assertJsonPath('data.auftrag.id', $zweiter->id);
        $this->agent('jobs/claim')->assertNoContent();
    }

    public function test_claim_ist_atomar(): void
    {
        $auftrag = $this->auftrag([['item', Item::factory()->create()]]);
        $agent = PrintAgent::create(['name' => 'A', 'last_seen_at' => now()]);

        // Simuliert einen zweiten Agent, der den Auftrag zwischen Lesen und UPDATE geholt hat
        PrintJob::where('id', $auftrag->id)->update(['status' => 'printing']);
        $this->assertNull(app(AgentAuftraege::class)->abholen($agent, null));

        // Zwei Abholungen hintereinander bekommen nie denselben Auftrag
        PrintJob::where('id', $auftrag->id)->update(['status' => 'pending']);
        $zweiter = $this->auftrag([['item', Item::factory()->create()]]);
        $a = app(AgentAuftraege::class)->abholen($agent, null);
        $b = app(AgentAuftraege::class)->abholen($agent, null);
        $this->assertNotSame($a->id, $b->id);
        $this->assertEqualsCanonicalizing([$auftrag->id, $zweiter->id], [$a->id, $b->id]);
    }

    public function test_claim_nur_fuer_eingelegtes_band(): void
    {
        $zwoelf = $this->auftrag([['item', Item::factory()->create()]], 12);
        $vierundzwanzig = $this->auftrag([['item', Item::factory()->create()]], 24);

        $this->agent('jobs/claim', ['bandbreite' => 24])->assertJsonPath('data.auftrag.id', $vierundzwanzig->id);
        $this->agent('jobs/claim', ['bandbreite' => 24])->assertNoContent();
        $this->assertSame('pending', $zwoelf->fresh()->status);
    }

    public function test_haengender_auftrag_geht_zurueck_auf_pending(): void
    {
        $auftrag = $this->auftrag([['item', Item::factory()->create()]]);
        $this->agent('jobs/claim')->assertOk();

        $this->travel(config('etiketten.claim_timeout_s') + 10)->seconds();

        $this->agent('jobs/claim')->assertOk()
            ->assertJsonPath('data.auftrag.id', $auftrag->id)
            ->assertJsonPath('data.auftrag.versuch', 2);
    }

    public function test_nach_max_versuchen_failed(): void
    {
        $auftrag = $this->auftrag([['item', Item::factory()->create()]]);

        for ($i = 0; $i < config('etiketten.max_versuche'); $i++) {
            $this->agent('jobs/claim')->assertOk();
            $this->travel(config('etiketten.claim_timeout_s') + 10)->seconds();
        }

        $this->agent('jobs/claim')->assertNoContent();
        $auftrag->refresh();
        $this->assertSame('failed', $auftrag->status);
        $this->assertStringContainsString('nicht zurückgemeldet', $auftrag->fehler);
    }

    public function test_teststreifen_wird_nach_zeitueberschreitung_nicht_wiederholt(): void
    {
        $test = app(DruckauftragErstellen::class)->teststreifen(User::factory()->create(['role' => 'editor']), 24);
        $this->agent('jobs/claim')->assertJsonPath('data.auftrag.id', $test->id);

        $this->travel(config('etiketten.claim_timeout_s') + 10)->seconds();

        $this->agent('jobs/claim')->assertNoContent();
        $test->refresh();
        $this->assertSame('failed', $test->status);
        $this->assertStringContainsString('nicht wiederholt', $test->fehler);
    }

    public function test_spaete_done_meldung_verhindert_zweiten_druck(): void
    {
        $item = Item::factory()->create();
        $auftrag = $this->auftrag([['item', $item]]);
        $this->agent('jobs/claim')->assertOk();

        // Meldung kommt erst nach der Zeitüberschreitung, der Auftrag ist schon zurückgestellt
        $this->travel(config('etiketten.claim_timeout_s') + 10)->seconds();
        app(AgentAuftraege::class)->abgelaufeneZuruecksetzen();
        $this->assertSame('pending', $auftrag->fresh()->status);

        $this->agent("jobs/{$auftrag->id}/result", ['status' => 'done'])->assertOk()->assertJsonPath('data.status', 'done');
        $this->assertNotNull($item->fresh()->etikett_gedruckt_am);
        $this->agent('jobs/claim')->assertNoContent();
    }

    public function test_spaete_meldung_nach_endgueltigem_timeout(): void
    {
        $auftrag = $this->auftrag([['item', Item::factory()->create()]]);
        for ($i = 0; $i < config('etiketten.max_versuche'); $i++) {
            $this->agent('jobs/claim')->assertOk();
            $this->travel(config('etiketten.claim_timeout_s') + 10)->seconds();
        }
        app(AgentAuftraege::class)->abgelaufeneZuruecksetzen();
        $this->assertSame('failed', $auftrag->fresh()->status);

        $this->agent("jobs/{$auftrag->id}/result", ['status' => 'done'])->assertOk()->assertJsonPath('data.status', 'done');
    }

    public function test_spaete_failed_meldung_stellt_nicht_zurueck(): void
    {
        $auftrag = $this->auftrag([['item', Item::factory()->create()]]);
        $this->agent('jobs/claim')->assertOk();
        $this->travel(config('etiketten.claim_timeout_s') + 10)->seconds();
        app(AgentAuftraege::class)->abgelaufeneZuruecksetzen();

        $this->agent("jobs/{$auftrag->id}/result", ['status' => 'failed', 'meldung' => 'Am PC abgebrochen'])->assertOk();
        $this->assertSame('failed', $auftrag->fresh()->status);
        $this->agent('jobs/claim')->assertNoContent();

        // «zurueck» auf einen nicht laufenden Auftrag bleibt abgelehnt
        $this->agent("jobs/{$auftrag->id}/result", ['status' => 'zurueck'])->assertStatus(409);
    }

    public function test_done_setzt_etikett_gedruckt_am(): void
    {
        $item = Item::factory()->create();
        $box = Box::factory()->create();
        $andere = Item::factory()->create();
        $auftrag = $this->auftrag([['item', $item], ['box', $box]]);
        $this->agent('jobs/claim')->assertOk();

        $this->agent("jobs/{$auftrag->id}/result", ['status' => 'done'])->assertOk()->assertJsonPath('data.status', 'done');

        $this->assertNotNull($item->fresh()->etikett_gedruckt_am);
        $this->assertNotNull($box->fresh()->etikett_gedruckt_am);
        $this->assertNull($andere->fresh()->etikett_gedruckt_am);
        $this->assertNotNull($auftrag->fresh()->finished_at);

        // Doppelte Meldung schadet nicht
        $this->agent("jobs/{$auftrag->id}/result", ['status' => 'done'])->assertOk();
    }

    public function test_failed_speichert_meldung_und_web_zeigt_sie(): void
    {
        $item = Item::factory()->create();
        $auftrag = $this->auftrag([['item', $item]]);
        $this->agent('jobs/claim')->assertOk();

        $this->agent("jobs/{$auftrag->id}/result", ['status' => 'failed', 'meldung' => 'Kein Band eingelegt'])->assertOk();

        $this->assertNull($item->fresh()->etikett_gedruckt_am);
        $this->actingAsRole('viewer');
        $this->getJson('/api/print/status')->assertJsonPath('data.auftraege.0.fehler', 'Kein Band eingelegt')
            ->assertJsonPath('data.auftraege.0.status', 'failed');
    }

    public function test_zurueck_stellt_auftrag_wieder_in_die_warteschlange(): void
    {
        $auftrag = $this->auftrag([['item', Item::factory()->create()]]);
        $this->agent('jobs/claim')->assertOk();

        $this->agent("jobs/{$auftrag->id}/result", ['status' => 'zurueck', 'meldung' => 'Drucker offline'])->assertOk();

        $auftrag->refresh();
        $this->assertSame('pending', $auftrag->status);
        $this->assertSame(0, $auftrag->versuche);
    }

    public function test_ergebnis_fuer_auftrag_der_nicht_in_arbeit_ist(): void
    {
        $auftrag = $this->auftrag([['item', Item::factory()->create()]]);

        $this->agent("jobs/{$auftrag->id}/result", ['status' => 'done'])->assertStatus(409);
        $this->agent('jobs/999/result', ['status' => 'done'])->assertNotFound();
    }

    public function test_pc_aus_auftraege_bleiben_pending_und_werden_spaeter_gedruckt(): void
    {
        $auftrag = $this->auftrag([['item', Item::factory()->create()]]);

        // Kein Agent meldet sich: Auftrag bleibt liegen, Web zeigt offline
        $this->travel(2)->hours();
        $this->actingAsRole('viewer');
        $this->getJson('/api/print/status')->assertJsonPath('data.agent.online', false)->assertJsonPath('data.offen', 1);
        $this->assertSame('pending', $auftrag->fresh()->status);

        // PC startet: Agent holt ihn ab
        $this->agent('jobs/claim')->assertJsonPath('data.auftrag.id', $auftrag->id);
    }
}
