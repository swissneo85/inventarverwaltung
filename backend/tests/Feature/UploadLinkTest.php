<?php

namespace Tests\Feature;

use App\Actions\UploadLinks\CreateUploadLink;
use App\Mcp\Servers\InventarServer;
use App\Mcp\Tools\UploadLinkErstellen;
use App\Models\Item;
use App\Models\UploadLink;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Mcp\McpTestCase;

/**
 * Schritt 10: Upload-Link vom Handy.
 */
class UploadLinkTest extends McpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
    }

    /** @return array{0: Item, 1: string, 2: UploadLink} */
    private function link(string $rolle = 'editor'): array
    {
        $item = Item::factory()->create(['name' => 'Bohrmaschine']);
        $user = User::factory()->create(['role' => $rolle]);
        ['link' => $link, 'url' => $url] = app(CreateUploadLink::class)->handle($item, $user);

        return [$item, parse_url($url, PHP_URL_PATH), $link];
    }

    private function bild(string $name = 'foto.jpg'): UploadedFile
    {
        return UploadedFile::fake()->image($name, 40, 30);
    }

    // ─── MCP-Werkzeug ───────────────────────────────────────────────────

    public function test_werkzeug_erstellt_link_mit_gehashtem_token(): void
    {
        $item = Item::factory()->create(['name' => 'Bohrmaschine']);

        $antwort = InventarServer::actingAs($this->mcpUser('editor'))
            ->tool(UploadLinkErstellen::class, ['gegenstand' => "I{$item->id}"])
            ->assertOk()
            ->assertSee("Upload-Link für I{$item->id} Bohrmaschine")
            ->assertSee('http://localhost/u/');

        $link = UploadLink::sole();
        $this->assertSame($item->id, $link->item_id);
        $this->assertSame(10, $link->max_files);
        $this->assertEqualsWithDelta(now()->addMinutes(15)->timestamp, $link->expires_at->timestamp, 5);
        $this->assertSame(64, strlen($link->token_hash));
    }

    public function test_werkzeug_nicht_fuer_viewer(): void
    {
        InventarServer::actingAs($this->mcpUser('viewer'))->tools()->assertNotRegistered(UploadLinkErstellen::class);
    }

    // ─── Seite ──────────────────────────────────────────────────────────

    public function test_seite_zeigt_gegenstand_und_setzt_schutz_header(): void
    {
        [$item, $pfad] = $this->link();

        $this->get($pfad)
            ->assertOk()
            ->assertSee("I{$item->id} Bohrmaschine")
            ->assertSee('noch 10 Dateien')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_falsches_oder_abgelaufenes_token(): void
    {
        $this->get('/u/'.str_repeat('a', 43))->assertStatus(410)->assertSee('Link abgelaufen');
        $this->get('/u/kurz')->assertNotFound();

        [, $pfad, $link] = $this->link();
        $this->travel(16)->minutes();
        $this->get($pfad)->assertStatus(410);
    }

    public function test_fotos_hochladen_mehrmals_bis_zur_grenze(): void
    {
        [$item, $pfad, $link] = $this->link();

        $this->post($pfad, ['art' => 'foto', 'dateien' => [$this->bild('a.jpg'), $this->bild('b.jpg')]])
            ->assertRedirect($pfad)
            ->assertSessionHas('meldung', '2 Dateien hochgeladen.');
        $this->assertSame(2, $item->images()->count());
        $this->assertSame(2, $link->refresh()->files_uploaded);

        $this->get($pfad)->assertSee('noch 8 Dateien');

        $acht = array_map(fn ($i) => $this->bild("{$i}.jpg"), range(1, 8));
        $this->post($pfad, ['art' => 'foto', 'dateien' => $acht])->assertSessionHas('meldung');
        $this->assertSame(10, $item->images()->count());

        $this->post($pfad, ['art' => 'foto', 'dateien' => [$this->bild()]])->assertStatus(410);
        $this->assertSame(10, $item->images()->count());
    }

    public function test_zu_viele_dateien_auf_einmal_werden_abgelehnt(): void
    {
        [$item, $pfad] = $this->link();
        $elf = array_map(fn ($i) => $this->bild("{$i}.jpg"), range(1, 11));

        $this->post($pfad, ['art' => 'foto', 'dateien' => $elf])->assertSessionHasErrors('dateien');
        $this->assertSame(0, $item->images()->count());
    }

    public function test_rechnung_als_pdf_wird_dokument(): void
    {
        [$item, $pfad] = $this->link();
        $pdf = UploadedFile::fake()->createWithContent('rechnung.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");

        $this->post($pfad, ['art' => 'quittung', 'dateien' => [$pdf]])->assertSessionHas('meldung');

        $this->assertDatabaseHas('item_documents', ['item_id' => $item->id, 'type' => 'quittung', 'name' => 'rechnung.pdf']);
        $this->assertSame(0, $item->images()->count());
    }

    public function test_falscher_dateityp_zaehlt_nicht(): void
    {
        [$item, $pfad, $link] = $this->link();
        $php = UploadedFile::fake()->createWithContent('boese.php', '<?php echo 1;');

        $this->post($pfad, ['art' => 'foto', 'dateien' => [$php]])->assertSessionHasErrors('dateien.0');

        $this->assertSame(0, $item->images()->count());
        $this->assertSame(0, $link->refresh()->files_uploaded);
    }

    public function test_link_gilt_nicht_mehr_wenn_benutzer_deaktiviert_oder_herabgestuft(): void
    {
        [$item, $pfad, $link] = $this->link();
        $link->user->update(['active' => false]);

        $this->post($pfad, ['art' => 'foto', 'dateien' => [$this->bild()]])->assertStatus(410);
        $this->assertSame(0, $item->images()->count());
        $this->assertSame(0, $link->refresh()->files_uploaded);

        [$item2, $pfad2, $link2] = $this->link();
        $link2->user->update(['role' => 'viewer']);
        $this->post($pfad2, ['art' => 'foto', 'dateien' => [$this->bild()]])->assertStatus(410);
        $this->assertSame(0, $item2->images()->count());
    }

    public function test_gegenstand_geloescht_link_weg(): void
    {
        [$item, $pfad] = $this->link();
        $item->delete();

        $this->get($pfad)->assertStatus(410);
        $this->assertSame(0, UploadLink::count());
    }

    public function test_upload_seite_gibt_es_auf_dem_mcp_host_nicht(): void
    {
        [, $pfad] = $this->link();

        $this->get(self::MCP.$pfad)->assertNotFound();
    }

    // ─── Aufräumen ──────────────────────────────────────────────────────

    public function test_prune_loescht_nur_seit_einem_tag_abgelaufene_links(): void
    {
        [, , $alt] = $this->link();
        [, , $neu] = $this->link();
        $alt->update(['expires_at' => now()->subDays(2)]);
        $neu->update(['expires_at' => now()->subHour()]);

        $this->artisan('upload-links:prune')->assertSuccessful();

        $this->assertModelMissing($alt);
        $this->assertModelExists($neu);
    }

    public function test_scheduler_enthaelt_aufraeumen(): void
    {
        $befehle = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->pluck('command')->implode("\n");

        $this->assertStringContainsString('upload-links:prune', $befehle);
        $this->assertStringContainsString('passport:purge', $befehle);
    }
}
