<?php

namespace Tests\Feature\Mcp;

use App\Actions\UploadLinks\CreateUploadLink;
use App\Mcp\Servers\InventarServer;
use App\Mcp\Support\Protokoll;
use App\Mcp\Tools\GegenstaendeVerschieben;
use App\Mcp\Tools\GegenstandAnlegen;
use App\Mcp\Tools\GegenstandAnzeigen;
use App\Mcp\Tools\GegenstandLoeschen;
use App\Mcp\Tools\RaeumeAuflisten;
use App\Models\Box;
use App\Models\Item;
use App\Models\McpLog;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/**
 * MCP-Protokoll: jeder Werkzeugaufruf und jeder Upload über einen Upload-Link.
 */
class McpProtokollTest extends McpTestCase
{
    public function test_lesender_aufruf_wird_protokolliert(): void
    {
        $user = $this->mcpUser('viewer');
        $item = Item::factory()->create(['name' => 'Zelt']);

        InventarServer::actingAs($user)->tool(GegenstandAnzeigen::class, ['gegenstand' => $item->id])->assertOk();

        $log = McpLog::sole();
        $this->assertSame('gegenstand-anzeigen', $log->werkzeug);
        $this->assertFalse($log->aendernd);
        $this->assertSame('ok', $log->status);
        $this->assertSame($user->id, $log->user_id);
        $this->assertSame($user->username, $log->username);
        $this->assertSame("I{$item->id}", $log->objekte);
        $this->assertSame(['gegenstand' => $item->id], $log->eingaben);
    }

    public function test_neuer_gegenstand_steht_mit_nummer_im_protokoll(): void
    {
        $box = Box::factory()->create();

        InventarServer::actingAs($this->mcpUser('editor'))
            ->tool(GegenstandAnlegen::class, ['name' => 'Hammer', 'box' => "B{$box->id}"])
            ->assertOk();

        $item = Item::where('name', 'Hammer')->sole();
        $log = McpLog::sole();
        $this->assertTrue($log->aendernd);
        $this->assertSame('ok', $log->status);
        $this->assertSame("B{$box->id} I{$item->id}", $log->objekte);
        $this->assertStringContainsString('Hammer', $log->zusammenfassung);
    }

    public function test_verschieben_listet_alle_gegenstaende(): void
    {
        $box = Box::factory()->create();
        $a = Item::factory()->create();
        $b = Item::factory()->create();

        InventarServer::actingAs($this->mcpUser('editor'))
            ->tool(GegenstaendeVerschieben::class, ['gegenstaende' => ["I{$a->id}", (string) $b->id], 'box' => (string) $box->id])
            ->assertOk();

        $objekte = explode(' ', McpLog::sole()->objekte);
        $this->assertEqualsCanonicalizing(["I{$a->id}", "I{$b->id}", "B{$box->id}"], $objekte);
    }

    public function test_fehlende_berechtigung_ist_abgelehnt(): void
    {
        // Normalfall: Für den Editor ist das Werkzeug unsichtbar, der Server lehnt ab, bevor es läuft.
        // Ändert sich die Rolle während einer Sitzung, lehnt handle() selbst ab und protokolliert.
        $item = Item::factory()->create(['name' => 'Zelt']);
        $editor = $this->mcpUser('editor');
        $this->actingAs($editor);

        $antwort = app(GegenstandLoeschen::class)->handle(
            new \Laravel\Mcp\Request(['gegenstand' => $item->id, 'bestaetigung' => 'Zelt'])
        );

        $this->assertTrue($antwort->isError());
        $log = McpLog::sole();
        $this->assertSame('gegenstand-loeschen', $log->werkzeug);
        $this->assertSame('abgelehnt', $log->status);
        $this->assertSame($editor->id, $log->user_id);
        $this->assertDatabaseHas('items', ['id' => $item->id]);
    }

    public function test_falsche_bestaetigung_ist_abgelehnt_und_fachfehler_ist_fehler(): void
    {
        $item = Item::factory()->create(['name' => 'Zelt']);
        $admin = $this->mcpUser('admin');

        InventarServer::actingAs($admin)
            ->tool(GegenstandLoeschen::class, ['gegenstand' => $item->id, 'bestaetigung' => 'Falsch'])
            ->assertHasErrors();
        InventarServer::actingAs($admin)
            ->tool(GegenstandAnzeigen::class, ['gegenstand' => 999999])
            ->assertHasErrors();

        [$loeschen, $anzeigen] = McpLog::orderBy('id')->get();
        $this->assertSame('abgelehnt', $loeschen->status);
        $this->assertSame('fehler', $anzeigen->status);
        $this->assertNotEmpty($anzeigen->zusammenfassung);
        $this->assertDatabaseHas('items', ['id' => $item->id]);
    }

    public function test_lange_eingaben_werden_gekuerzt(): void
    {
        InventarServer::actingAs($this->mcpUser('editor'))
            ->tool(GegenstandAnlegen::class, ['name' => 'Lampe', 'notizen' => str_repeat('x', 5000)])
            ->assertOk();

        $this->assertLessThan(300, mb_strlen(McpLog::sole()->eingaben['notizen']));
    }

    public function test_kennungen_aus_eingaben(): void
    {
        $this->assertSame(
            ['I5', 'I7', 'B3', 'R2', 'B9'],
            Protokoll::kennungenAusEingaben([
                'gegenstaende' => ['i5', '7'], 'box' => '3', 'raum' => 'R2', 'inhalt_nach' => 'box:B9', 'name' => '12',
            ]),
        );
    }

    public function test_upload_ueber_link_wird_protokolliert(): void
    {
        Storage::fake('public');
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        $item = Item::factory()->create();
        $user = User::factory()->create(['role' => 'editor']);
        ['url' => $url] = app(CreateUploadLink::class)->handle($item, $user);

        $this->post(parse_url($url, PHP_URL_PATH), [
            'art' => 'foto',
            'dateien' => [UploadedFile::fake()->image('a.jpg', 40, 30), UploadedFile::fake()->image('b.jpg', 40, 30)],
        ])->assertSessionHas('meldung');

        $log = McpLog::sole();
        $this->assertSame('upload-link', $log->werkzeug);
        $this->assertSame($user->id, $log->user_id);
        $this->assertSame("I{$item->id}", $log->objekte);
        $this->assertSame("2 × Foto zu I{$item->id} hochgeladen", $log->zusammenfassung);
    }

    public function test_api_nur_fuer_admin_mit_filtern(): void
    {
        $peter = $this->mcpUser('admin');
        InventarServer::actingAs($peter)->tool(RaeumeAuflisten::class, [])->assertOk();
        InventarServer::actingAs($peter)->tool(GegenstandAnlegen::class, ['name' => 'Hammer'])->assertOk();

        Sanctum::actingAs(User::factory()->create(['role' => 'editor']));
        $this->getJson('/api/logs/mcp')->assertForbidden();

        Sanctum::actingAs(User::find($peter->id));
        $this->getJson('/api/logs/mcp')->assertOk()->assertJsonCount(2, 'data.data');
        $this->getJson('/api/logs/mcp?nur_aenderungen=1')->assertOk()
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.werkzeug', 'gegenstand-anlegen');
        $this->getJson('/api/logs/mcp?werkzeug=raeume-auflisten')->assertOk()->assertJsonCount(1, 'data.data');
        $this->getJson('/api/logs/mcp/filter')->assertOk()
            ->assertJsonPath('data.werkzeuge', ['gegenstand-anlegen', 'raeume-auflisten'])
            ->assertJsonPath('data.aufbewahrung_tage', 180);
    }

    public function test_alte_eintraege_werden_geloescht(): void
    {
        $alt = McpLog::create(['werkzeug' => 'raeume-auflisten', 'status' => 'ok']);
        $alt->forceFill(['created_at' => now()->subDays(181)])->save();
        McpLog::create(['werkzeug' => 'raeume-auflisten', 'status' => 'ok']);

        Artisan::call('mcp-logs:prune');

        $this->assertSame(1, McpLog::count());
        $this->assertDatabaseMissing('mcp_logs', ['id' => $alt->id]);
    }

    public function test_listen_haben_eine_anzahl_als_zusammenfassung(): void
    {
        \App\Models\Room::factory()->count(3)->create();
        $ober = \App\Models\Category::factory()->create();
        \App\Models\Category::factory()->create(['parent_id' => $ober->id]);
        \Database\Factories\PersonFactory::new()->count(2)->create();
        Box::factory()->count(2)->create();
        $user = $this->mcpUser('admin');

        foreach ([RaeumeAuflisten::class, \App\Mcp\Tools\KategorienAuflisten::class, \App\Mcp\Tools\PersonenAuflisten::class, \App\Mcp\Tools\BoxenAuflisten::class] as $werkzeug) {
            InventarServer::actingAs($user)->tool($werkzeug, [])->assertOk();
        }

        $this->assertSame(
            [\App\Models\Room::count().' Räume', '2 Kategorien', '2 Personen', '2 Boxen'],
            McpLog::orderBy('id')->pluck('zusammenfassung')->all(),
        );
    }
}
