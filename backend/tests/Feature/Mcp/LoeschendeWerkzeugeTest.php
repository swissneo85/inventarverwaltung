<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\InventarServer;
use App\Mcp\Tools\BoxLoeschen;
use App\Mcp\Tools\FotoLoeschen;
use App\Mcp\Tools\GegenstaendeStatusSetzen;
use App\Mcp\Tools\GegenstaendeVerschieben;
use App\Mcp\Tools\GegenstandLoeschen;
use App\Mcp\Tools\RaumLoeschen;
use App\Models\Box;
use App\Models\Item;
use App\Models\ItemImage;
use App\Models\Room;
use Illuminate\Support\Facades\Storage;

/**
 * Schritt 8: Löschen und Massenänderungen.
 */
class LoeschendeWerkzeugeTest extends McpTestCase
{
    private const NUR_ADMIN = [GegenstandLoeschen::class, BoxLoeschen::class, RaumLoeschen::class, FotoLoeschen::class];

    private const MASSEN = [GegenstaendeVerschieben::class, GegenstaendeStatusSetzen::class];

    // ─── Rechte und Annotationen ────────────────────────────────────────

    public function test_loeschen_nur_fuer_admin_massenaenderungen_ab_editor(): void
    {
        InventarServer::actingAs($this->mcpUser('viewer'))->tools()
            ->assertNotRegistered([...self::NUR_ADMIN, ...self::MASSEN]);

        InventarServer::actingAs($this->mcpUser('editor'))->tools()
            ->assertRegistered(self::MASSEN)
            ->assertNotRegistered(self::NUR_ADMIN);

        InventarServer::actingAs($this->mcpUser('admin'))->tools()
            ->assertRegistered([...self::NUR_ADMIN, ...self::MASSEN]);
    }

    public function test_editor_kann_nicht_loeschen(): void
    {
        $item = Item::factory()->create(['name' => 'Zelt']);

        InventarServer::actingAs($this->mcpUser('editor'))
            ->tool(GegenstandLoeschen::class, ['gegenstand' => $item->id, 'bestaetigung' => 'Zelt'])
            ->assertHasErrors();

        $this->assertDatabaseHas('items', ['id' => $item->id]);
    }

    public function test_alle_sind_destruktiv_markiert(): void
    {
        foreach ([...self::NUR_ADMIN, ...self::MASSEN] as $klasse) {
            $annotationen = (new \ReflectionClass($klasse))->newInstanceWithoutConstructor()->toArray()['annotations'];
            $this->assertTrue($annotationen['destructiveHint'], $klasse);
            $this->assertArrayNotHasKey('readOnlyHint', $annotationen, $klasse);
        }
    }

    // ─── gegenstand-loeschen ────────────────────────────────────────────

    public function test_gegenstand_loeschen_verlangt_den_namen_als_bestaetigung(): void
    {
        $item = Item::factory()->create(['name' => 'Altes Zelt']);

        InventarServer::actingAs($this->mcpUser('admin'))
            ->tool(GegenstandLoeschen::class, ['gegenstand' => $item->id, 'bestaetigung' => 'ja'])
            ->assertHasErrors(['Nicht gelöscht.']);
        $this->assertDatabaseHas('items', ['id' => $item->id]);

        InventarServer::actingAs($this->mcpUser('admin'))
            ->tool(GegenstandLoeschen::class, ['gegenstand' => "I{$item->id}", 'bestaetigung' => ' altes  zelt '])
            ->assertOk()
            ->assertSee("Gelöscht: I{$item->id} Altes Zelt");
        $this->assertDatabaseMissing('items', ['id' => $item->id]);
    }

    public function test_gegenstand_loeschen_verschiebt_zubehoer_an_seinen_ort(): void
    {
        $box = Box::factory()->create();
        $bohrer = Item::factory()->inBox($box)->create(['name' => 'Bohrer']);
        $akku = Item::factory()->accessoryOf($bohrer)->create();

        InventarServer::actingAs($this->mcpUser('admin'))
            ->tool(GegenstandLoeschen::class, ['gegenstand' => $bohrer->id, 'bestaetigung' => 'Bohrer'])
            ->assertOk()
            ->assertSee('1 Zubehörteile liegen jetzt hier');

        $akku->refresh();
        $this->assertNull($akku->parent_item_id);
        $this->assertSame($box->id, $akku->box_id);
    }

    public function test_api_loescht_gegenstand_mit_zubehoer_weiterhin_nicht(): void
    {
        $bohrer = Item::factory()->create();
        Item::factory()->accessoryOf($bohrer)->create();

        $this->actingAs(\App\Models\User::factory()->create(['role' => 'admin']), 'sanctum')
            ->deleteJson("/api/items/{$bohrer->id}")
            ->assertStatus(422);

        $this->assertDatabaseHas('items', ['id' => $bohrer->id]);
    }

    // ─── box-loeschen ───────────────────────────────────────────────────

    public function test_volle_box_ohne_ziel_liefert_inhaltsliste(): void
    {
        $box = Box::factory()->create(['name' => 'Kiste']);
        Item::factory()->inBox($box)->create(['name' => 'Hammer']);

        InventarServer::actingAs($this->mcpUser('admin'))
            ->tool(BoxLoeschen::class, ['box' => $box->id, 'bestaetigung' => 'Kiste'])
            ->assertHasErrors(['enthält 1 Gegenstände', 'Hammer']);

        $this->assertDatabaseHas('boxes', ['id' => $box->id]);
    }

    public function test_box_loeschen_mit_ziel_verschiebt_inhalt_auch_archivierten(): void
    {
        $keller = Room::factory()->create(['name' => 'Keller']);
        $box = Box::factory()->create(['name' => 'Kiste']);
        $aktiv = Item::factory()->inBox($box)->create();
        $entsorgt = Item::factory()->inBox($box)->withStatus('entsorgt')->create();

        InventarServer::actingAs($this->mcpUser('admin'))
            ->tool(BoxLoeschen::class, ['box' => $box->id, 'bestaetigung' => 'Kiste', 'inhalt_nach' => 'raum:Keller'])
            ->assertOk()
            ->assertSee("2 Gegenstände liegen jetzt hier: R{$keller->id} Keller");

        $this->assertDatabaseMissing('boxes', ['id' => $box->id]);
        $this->assertSame($keller->id, $aktiv->refresh()->room_id);
        $this->assertSame($keller->id, $entsorgt->refresh()->room_id);
    }

    public function test_box_loeschen_in_sich_selbst_wird_abgelehnt(): void
    {
        $box = Box::factory()->create(['name' => 'Kiste']);
        Item::factory()->inBox($box)->create();

        InventarServer::actingAs($this->mcpUser('admin'))
            ->tool(BoxLoeschen::class, ['box' => $box->id, 'bestaetigung' => 'Kiste', 'inhalt_nach' => "box:B{$box->id}"])
            ->assertHasErrors(['die gelöscht wird']);

        $this->assertDatabaseHas('boxes', ['id' => $box->id]);
    }

    public function test_box_loeschen_mit_unverstaendlichem_ziel(): void
    {
        $box = Box::factory()->create(['name' => 'Kiste']);

        InventarServer::actingAs($this->mcpUser('admin'))
            ->tool(BoxLoeschen::class, ['box' => $box->id, 'bestaetigung' => 'Kiste', 'inhalt_nach' => 'Keller'])
            ->assertHasErrors(['verstehe ich nicht']);
    }

    public function test_leere_box_wird_geloescht(): void
    {
        $box = Box::factory()->create(['name' => 'Kiste']);

        InventarServer::actingAs($this->mcpUser('admin'))
            ->tool(BoxLoeschen::class, ['box' => $box->id, 'bestaetigung' => 'Kiste'])
            ->assertOk();

        $this->assertDatabaseMissing('boxes', ['id' => $box->id]);
    }

    // ─── raum-loeschen ──────────────────────────────────────────────────

    public function test_raum_loeschen_in_die_inbox(): void
    {
        $raum = Room::factory()->create(['name' => 'Estrich']);
        $box = Box::factory()->create(['room_id' => $raum->id]);
        $inBox = Item::factory()->inBox($box)->create();
        $lose = Item::factory()->inRoom($raum)->create();

        InventarServer::actingAs($this->mcpUser('admin'))
            ->tool(RaumLoeschen::class, ['raum' => $raum->id, 'bestaetigung' => 'Estrich', 'inhalt_nach' => 'inbox'])
            ->assertOk()
            ->assertSee('1 lose Gegenstände und 1 Boxen liegen jetzt hier: Inbox');

        $this->assertDatabaseMissing('rooms', ['id' => $raum->id]);
        $this->assertTrue((bool) $lose->refresh()->is_in_inbox);
        $this->assertTrue((bool) $box->refresh()->is_in_inbox);
        $this->assertSame($box->id, $inBox->refresh()->box_id);
    }

    public function test_raum_loeschen_in_anderen_raum(): void
    {
        $alt = Room::factory()->create(['name' => 'Estrich']);
        $neu = Room::factory()->create(['name' => 'Keller']);
        $box = Box::factory()->create(['room_id' => $alt->id]);
        $lose = Item::factory()->inRoom($alt)->create();

        InventarServer::actingAs($this->mcpUser('admin'))
            ->tool(RaumLoeschen::class, ['raum' => 'Estrich', 'bestaetigung' => 'Estrich', 'inhalt_nach' => "raum:R{$neu->id}"])
            ->assertOk();

        $this->assertSame($neu->id, $lose->refresh()->room_id);
        $this->assertSame($neu->id, $box->refresh()->room_id);
    }

    public function test_voller_raum_ohne_ziel_und_box_als_ziel_werden_abgelehnt(): void
    {
        $raum = Room::factory()->create(['name' => 'Estrich']);
        Item::factory()->inRoom($raum)->create();
        $box = Box::factory()->create();

        InventarServer::actingAs($this->mcpUser('admin'))
            ->tool(RaumLoeschen::class, ['raum' => $raum->id, 'bestaetigung' => 'Estrich'])
            ->assertHasErrors(['enthält 1 lose Gegenstände']);

        InventarServer::actingAs($this->mcpUser('admin'))
            ->tool(RaumLoeschen::class, ['raum' => $raum->id, 'bestaetigung' => 'Estrich', 'inhalt_nach' => "box:{$box->id}"])
            ->assertHasErrors(['verstehe ich nicht']);

        $this->assertDatabaseHas('rooms', ['id' => $raum->id]);
    }

    // ─── foto-loeschen ──────────────────────────────────────────────────

    public function test_foto_loeschen_entfernt_datei_und_eintrag(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('images/a.jpg', 'x');
        $item = Item::factory()->create();
        $foto = ItemImage::create([
            'imageable_type' => Item::class, 'imageable_id' => $item->id,
            'filename' => 'a.jpg', 'path' => 'images/a.jpg', 'mime_type' => 'image/jpeg', 'size' => 1,
        ]);

        InventarServer::actingAs($this->mcpUser('admin'))
            ->tool(FotoLoeschen::class, ['foto' => $foto->id])
            ->assertOk()
            ->assertSee("Foto {$foto->id} von I{$item->id}");

        $this->assertDatabaseMissing('item_images', ['id' => $foto->id]);
        Storage::disk('public')->assertMissing('images/a.jpg');
    }

    public function test_foto_loeschen_unbekannt(): void
    {
        InventarServer::actingAs($this->mcpUser('admin'))
            ->tool(FotoLoeschen::class, ['foto' => 999])
            ->assertHasErrors(['nicht gefunden']);
    }

    // ─── gegenstaende-verschieben ───────────────────────────────────────

    public function test_verschieben_mehrerer_gegenstaende_mit_vorher_nachher(): void
    {
        $keller = Room::factory()->create(['name' => 'Keller']);
        $box = Box::factory()->create(['name' => 'Kiste']);
        $a = Item::factory()->inRoom($keller)->create(['name' => 'Hammer']);
        $b = Item::factory()->create(['name' => 'Zange']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeVerschieben::class, ['gegenstaende' => ["I{$a->id}", (string) $b->id, "I{$a->id}"], 'box' => 'Kiste'])
            ->assertOk()
            ->assertSee("2 Gegenstände verschoben nach B{$box->id} Kiste")
            ->assertSee("I{$a->id} Hammer: R{$keller->id} Keller → B{$box->id} Kiste")
            ->assertSee("I{$b->id} Zange: Inbox → B{$box->id} Kiste");

        $this->assertSame($box->id, $a->refresh()->box_id);
        $this->assertSame($box->id, $b->refresh()->box_id);
    }

    public function test_verschieben_alles_oder_nichts_bei_unbekannter_kennung(): void
    {
        $box = Box::factory()->create();
        $a = Item::factory()->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeVerschieben::class, ['gegenstaende' => [$a->id, 'I999'], 'box' => $box->id])
            ->assertHasErrors(['Gegenstand «I999» nicht gefunden.']);

        $this->assertNull($a->refresh()->box_id);
    }

    public function test_verschieben_verlangt_genau_ein_ziel_und_hoechstens_50(): void
    {
        $a = Item::factory()->create();
        $box = Box::factory()->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeVerschieben::class, ['gegenstaende' => [$a->id]])
            ->assertHasErrors(['genau ein Ziel']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeVerschieben::class, ['gegenstaende' => [$a->id], 'box' => $box->id, 'inbox' => true])
            ->assertHasErrors(['genau ein Ziel']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeVerschieben::class, ['gegenstaende' => range(1, 51), 'inbox' => true])
            ->assertHasErrors(['Höchstens 50']);
    }

    public function test_verschieben_in_die_inbox(): void
    {
        $raum = Room::factory()->create();
        $a = Item::factory()->inRoom($raum)->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeVerschieben::class, ['gegenstaende' => [$a->id], 'inbox' => true])
            ->assertOk();

        $this->assertTrue((bool) $a->refresh()->is_in_inbox);
    }

    // ─── gegenstaende-status-setzen ─────────────────────────────────────

    public function test_status_setzen_mit_datum_und_notiz_und_zuruecksetzen(): void
    {
        $a = Item::factory()->create(['name' => 'Velo']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeStatusSetzen::class, [
                'gegenstaende' => ["I{$a->id}"], 'status' => 'verkauft', 'datum' => '2026-11-30', 'notiz' => 'Ricardo',
            ])
            ->assertOk()
            ->assertSee("I{$a->id} Velo (vorher: aktiv)");

        $a->refresh();
        $this->assertSame('verkauft', $a->status);
        $this->assertSame('2026-11-30', $a->status_datum->format('Y-m-d'));
        $this->assertSame('Ricardo', $a->status_notiz);

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeStatusSetzen::class, ['gegenstaende' => [$a->id], 'status' => 'aktiv'])
            ->assertOk();

        $a->refresh();
        $this->assertSame('aktiv', $a->status);
        $this->assertNull($a->status_datum);
    }

    public function test_status_setzen_ohne_datum_nimmt_heute_und_lehnt_unbekannten_status_ab(): void
    {
        $a = Item::factory()->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeStatusSetzen::class, ['gegenstaende' => [$a->id], 'status' => 'entsorgt'])
            ->assertOk();
        $this->assertSame(now()->toDateString(), $a->refresh()->status_datum->format('Y-m-d'));

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeStatusSetzen::class, ['gegenstaende' => [$a->id], 'status' => 'kaputt'])
            ->assertHasErrors(['Ungültiger Status']);
        $this->assertSame('entsorgt', $a->refresh()->status);
    }
}
