<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\InventarServer;
use App\Mcp\Tools\BoxAnlegen;
use App\Mcp\Tools\BoxInRaumStellen;
use App\Mcp\Tools\BoxUmbenennen;
use App\Mcp\Tools\GegenstandAnlegen;
use App\Mcp\Tools\GegenstandBearbeiten;
use App\Mcp\Tools\GegenstandInBoxLegen;
use App\Mcp\Tools\GegenstandInRaumLegen;
use App\Mcp\Tools\GegenstandVerleihen;
use App\Mcp\Tools\GegenstandZuruecknehmen;
use App\Mcp\Tools\InboxEintragErledigen;
use App\Mcp\Tools\KategorieAnlegen;
use App\Mcp\Tools\PersonAnlegen;
use App\Mcp\Tools\RaumAnlegen;
use App\Mcp\Tools\RaumUmbenennen;
use App\Mcp\Tools\ZubehoerZuordnen;
use App\Models\Box;
use App\Models\Category;
use App\Models\Item;
use App\Models\Person;
use App\Models\Room;
use Database\Factories\PersonFactory;

/**
 * Schritt 7: schreibende Werkzeuge ohne Löschen.
 */
class SchreibendeWerkzeugeTest extends McpTestCase
{
    private const SCHREIBEND = [
        GegenstandAnlegen::class, GegenstandBearbeiten::class, GegenstandInBoxLegen::class,
        GegenstandInRaumLegen::class, ZubehoerZuordnen::class, GegenstandVerleihen::class,
        GegenstandZuruecknehmen::class, InboxEintragErledigen::class, BoxAnlegen::class,
        BoxUmbenennen::class, BoxInRaumStellen::class, RaumAnlegen::class, RaumUmbenennen::class,
        KategorieAnlegen::class, PersonAnlegen::class,
    ];

    private const IDEMPOTENT = [
        GegenstandBearbeiten::class, GegenstandInBoxLegen::class, GegenstandInRaumLegen::class,
        ZubehoerZuordnen::class, GegenstandZuruecknehmen::class, BoxUmbenennen::class,
        BoxInRaumStellen::class, RaumUmbenennen::class,
    ];

    // ─── Rechte und Annotationen ────────────────────────────────────────

    public function test_viewer_sieht_keine_schreibenden_werkzeuge(): void
    {
        InventarServer::actingAs($this->mcpUser('viewer'))->tools()->assertNotRegistered(self::SCHREIBEND);
    }

    public function test_editor_und_admin_sehen_die_schreibenden_werkzeuge(): void
    {
        foreach (['editor', 'admin'] as $rolle) {
            InventarServer::actingAs($this->mcpUser($rolle))->tools()->assertRegistered(self::SCHREIBEND);
        }
    }

    public function test_viewer_kann_schreibendes_werkzeug_nicht_aufrufen(): void
    {
        InventarServer::actingAs($this->mcpUser('viewer'))
            ->tool(RaumAnlegen::class, ['name' => 'Estrich'])
            ->assertHasErrors();

        $this->assertDatabaseMissing('rooms', ['name' => 'Estrich']);
    }

    public function test_werkzeugliste_ueber_http_haengt_von_der_rolle_ab(): void
    {
        $namen = function (string $rolle): array {
            \Laravel\Passport\Passport::actingAs($this->mcpUser($rolle), ['mcp:use'], 'api');

            return collect($this->postJson(self::MCP.'/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
                ->assertOk()->json('result.tools'))->pluck('name')->all();
        };

        $viewer = $namen('viewer');
        $editor = $namen('editor');

        $this->assertNotContains('raum-anlegen', $viewer);
        $this->assertContains('raeume-auflisten', $viewer);
        $this->assertContains('raum-anlegen', $editor);
    }

    public function test_viewer_kann_schreibendes_werkzeug_ueber_http_nicht_aufrufen(): void
    {
        \Laravel\Passport\Passport::actingAs($this->mcpUser('viewer'), ['mcp:use'], 'api');

        $this->postJson(self::MCP.'/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'raum-anlegen', 'arguments' => ['name' => 'Estrich']],
        ]);

        $this->assertDatabaseMissing('rooms', ['name' => 'Estrich']);
    }

    public function test_annotationen_der_schreibenden_werkzeuge(): void
    {
        foreach (self::SCHREIBEND as $klasse) {
            $annotationen = (new \ReflectionClass($klasse))->newInstanceWithoutConstructor()->toArray()['annotations'];
            $this->assertArrayNotHasKey('readOnlyHint', $annotationen, $klasse);
            $this->assertArrayNotHasKey('destructiveHint', $annotationen, $klasse);
            $this->assertFalse($annotationen['openWorldHint'], $klasse);
            $this->assertSame(in_array($klasse, self::IDEMPOTENT, true), $annotationen['idempotentHint'] ?? false, $klasse);
        }
    }

    // ─── gegenstand-anlegen ─────────────────────────────────────────────

    public function test_anlegen_ohne_ort_landet_in_der_inbox(): void
    {
        $kat = Category::factory()->create(['name' => 'Werkzeug']);
        $paul = PersonFactory::new()->create(['name' => 'Paul Muster']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstandAnlegen::class, [
                'name' => 'Bohrmaschine', 'marke' => 'Bosch', 'kaufpreis' => 129.9, 'waehrung' => 'eur',
                'kaufdatum' => '2025-03-01', 'kategorie' => 'werkzeug', 'besitzer' => 'Paul',
            ])
            ->assertOk()
            ->assertSee('Angelegt:')
            ->assertStructuredContentPath('in_inbox', true)
            ->assertStructuredContentPath('kategorie', 'Werkzeug');

        $this->assertDatabaseHas('items', [
            'name' => 'Bohrmaschine', 'brand' => 'Bosch', 'currency' => 'EUR', 'category_id' => $kat->id,
            'person_id' => $paul->id, 'is_in_inbox' => true,
        ]);
    }

    public function test_anlegen_in_box(): void
    {
        $box = Box::factory()->create(['name' => 'Werkzeugkiste']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstandAnlegen::class, ['name' => 'Hammer', 'box' => "B{$box->id}"])
            ->assertOk();

        $this->assertDatabaseHas('items', ['name' => 'Hammer', 'box_id' => $box->id, 'is_in_inbox' => false]);
    }

    public function test_anlegen_mit_zwei_orten_wird_abgelehnt(): void
    {
        $box = Box::factory()->create();
        $raum = Room::factory()->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstandAnlegen::class, ['name' => 'Hammer', 'box' => $box->id, 'raum' => $raum->id])
            ->assertHasErrors(['Bitte nur einen Ort angeben: box, raum oder gehoert_zu.']);

        $this->assertDatabaseMissing('items', ['name' => 'Hammer']);
    }

    public function test_anlegen_mit_ungueltigem_preis_nennt_den_deutschen_parameter(): void
    {
        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstandAnlegen::class, ['name' => 'Hammer', 'kaufpreis' => 'teuer'])
            ->assertHasErrors(['kaufpreis']);
    }

    public function test_anlegen_mit_mehrdeutiger_kategorie_nennt_kandidaten(): void
    {
        Category::factory()->create(['name' => 'Gartenwerkzeug']);
        Category::factory()->create(['name' => 'Handwerkzeug']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstandAnlegen::class, ['name' => 'Hammer', 'kategorie' => 'werkzeug'])
            ->assertHasErrors(['ist nicht eindeutig']);
    }

    public function test_kaufpreis_bleibt_in_der_antwort_verborgen_ohne_recht(): void
    {
        InventarServer::actingAs($this->mcpUser('editor', ['kaufpreis_sichtbar' => false]))
            ->tool(GegenstandAnlegen::class, ['name' => 'Hammer', 'kaufpreis' => 20])
            ->assertOk()
            ->assertStructuredContentMissingPath('kaufpreis');
    }

    // ─── gegenstand-bearbeiten ──────────────────────────────────────────

    public function test_bearbeiten_aendert_nur_uebergebene_felder_und_leert_mit_leerem_string(): void
    {
        $item = Item::factory()->create(['name' => 'Bohrer', 'brand' => 'Bosch', 'model' => 'PSB', 'notes' => 'alt']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstandBearbeiten::class, ['gegenstand' => "I{$item->id}", 'modell' => 'PSB 18', 'notizen' => ''])
            ->assertOk()
            ->assertSee('Gespeichert:');

        $item->refresh();
        $this->assertSame('Bosch', $item->brand);
        $this->assertSame('PSB 18', $item->model);
        $this->assertNull($item->notes);
    }

    public function test_bearbeiten_leere_waehrung_und_menge_setzen_standardwerte(): void
    {
        $item = Item::factory()->create(['currency' => 'EUR', 'quantity' => 3]);

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstandBearbeiten::class, ['gegenstand' => $item->id, 'waehrung' => '', 'menge' => ''])
            ->assertOk();

        $item->refresh();
        $this->assertSame('CHF', $item->currency);
        $this->assertEquals(1, $item->quantity);
    }

    public function test_bearbeiten_ohne_felder_meldet_fehler(): void
    {
        $item = Item::factory()->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstandBearbeiten::class, ['gegenstand' => $item->id])
            ->assertHasErrors(['Keine Felder zum Ändern angegeben.']);
    }

    public function test_bearbeiten_aendert_den_ort_nicht(): void
    {
        $box = Box::factory()->create();
        $item = Item::factory()->inBox($box)->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstandBearbeiten::class, ['gegenstand' => $item->id, 'name' => 'Neu', 'raum' => 1])
            ->assertOk();

        $this->assertSame($box->id, $item->refresh()->box_id);
    }

    public function test_bearbeiten_unbekannter_gegenstand(): void
    {
        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstandBearbeiten::class, ['gegenstand' => 'I999', 'name' => 'x'])
            ->assertHasErrors(['Gegenstand «I999» nicht gefunden.']);
    }

    // ─── Verschieben und Zubehör ────────────────────────────────────────

    public function test_in_box_legen_meldet_den_alten_ort(): void
    {
        $keller = Room::factory()->create(['name' => 'Keller']);
        $box = Box::factory()->create(['name' => 'Kiste', 'room_id' => $keller->id]);
        $item = Item::factory()->inRoom($keller)->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstandInBoxLegen::class, ['gegenstand' => $item->id, 'box' => 'Kiste'])
            ->assertOk()
            ->assertSee("Verschoben (vorher: R{$keller->id} Keller)");

        $item->refresh();
        $this->assertSame($box->id, $item->box_id);
        $this->assertNull($item->room_id);
    }

    public function test_in_raum_legen_ohne_raum_nimmt_den_raum_der_box(): void
    {
        $keller = Room::factory()->create();
        $box = Box::factory()->create(['room_id' => $keller->id]);
        $item = Item::factory()->inBox($box)->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstandInRaumLegen::class, ['gegenstand' => $item->id])
            ->assertOk();

        $item->refresh();
        $this->assertSame($keller->id, $item->room_id);
        $this->assertNull($item->box_id);
    }

    public function test_in_raum_legen_ohne_raum_und_ohne_box_meldet_fehler(): void
    {
        $item = Item::factory()->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstandInRaumLegen::class, ['gegenstand' => $item->id])
            ->assertHasErrors(['Bitte einen Raum angeben']);
    }

    public function test_zubehoer_zuordnen_verhindert_zirkel(): void
    {
        $bohrer = Item::factory()->create();
        $akku = Item::factory()->accessoryOf($bohrer)->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(ZubehoerZuordnen::class, ['gegenstand' => $bohrer->id, 'gehoert_zu' => $akku->id])
            ->assertHasErrors(['Zirkelbezug erkannt.']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(ZubehoerZuordnen::class, ['gegenstand' => $bohrer->id, 'gehoert_zu' => $bohrer->id])
            ->assertHasErrors();

        $this->assertNull($bohrer->refresh()->parent_item_id);
    }

    public function test_zubehoer_zuordnen(): void
    {
        $bohrer = Item::factory()->create();
        $akku = Item::factory()->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(ZubehoerZuordnen::class, ['gegenstand' => "I{$akku->id}", 'gehoert_zu' => "I{$bohrer->id}"])
            ->assertOk();

        $this->assertSame($bohrer->id, $akku->refresh()->parent_item_id);
        $this->assertFalse((bool) $akku->is_in_inbox);
    }

    // ─── Inbox ──────────────────────────────────────────────────────────

    public function test_inbox_eintrag_erledigen_setzt_felder_und_ort(): void
    {
        $box = Box::factory()->create();
        $item = Item::factory()->create(['name' => 'Schnellerfassung 05.12.2026 19:12']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(InboxEintragErledigen::class, [
                'gegenstand' => $item->id, 'name' => 'Akkuschrauber', 'marke' => 'Makita', 'box' => $box->id,
            ])
            ->assertOk()
            ->assertSee('Einsortiert:');

        $item->refresh();
        $this->assertSame('Akkuschrauber', $item->name);
        $this->assertSame('Makita', $item->brand);
        $this->assertSame($box->id, $item->box_id);
        $this->assertFalse((bool) $item->is_in_inbox);
    }

    public function test_inbox_eintrag_erledigen_verlangt_einen_ort(): void
    {
        $item = Item::factory()->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(InboxEintragErledigen::class, ['gegenstand' => $item->id, 'name' => 'Akkuschrauber'])
            ->assertHasErrors(['Bitte einen Ort angeben']);

        $this->assertTrue((bool) $item->refresh()->is_in_inbox);
    }

    public function test_inbox_eintrag_erledigen_nur_fuer_inbox_gegenstaende(): void
    {
        $raum = Room::factory()->create();
        $item = Item::factory()->inRoom($raum)->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(InboxEintragErledigen::class, ['gegenstand' => $item->id, 'name' => 'X', 'raum' => $raum->id])
            ->assertHasErrors(['liegt nicht in der Inbox']);
    }

    // ─── Ausleihe und Personen ──────────────────────────────────────────

    public function test_verleihen_und_zuruecknehmen(): void
    {
        $paul = PersonFactory::new()->create(['name' => 'Paul Muster']);
        $item = Item::factory()->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstandVerleihen::class, ['gegenstand' => $item->id, 'person' => 'paul'])
            ->assertOk()
            ->assertSee('Ausgeliehen an Paul Muster');
        $this->assertSame($paul->id, $item->refresh()->loaned_to_person_id);

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstandZuruecknehmen::class, ['gegenstand' => $item->id])
            ->assertOk()
            ->assertSee('Zurück von Paul Muster');
        $this->assertNull($item->refresh()->loaned_to_person_id);
    }

    public function test_verleihen_an_unbekannte_person_legt_niemanden_an(): void
    {
        $item = Item::factory()->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstandVerleihen::class, ['gegenstand' => $item->id, 'person' => 'Paul'])
            ->assertHasErrors(['Person «Paul» nicht gefunden.']);

        $this->assertSame(0, Person::count());
    }

    public function test_verleihen_beschreibung_verlangt_rueckfrage_nach_vollem_namen(): void
    {
        $this->assertStringContainsString('vollen Namen', (new GegenstandVerleihen)->description());
        $this->assertStringContainsString('vollen Namen', (new PersonAnlegen)->description());
    }

    public function test_person_anlegen_und_doppelte_person_ablehnen(): void
    {
        InventarServer::actingAs($this->mcpUser())
            ->tool(PersonAnlegen::class, ['name' => ' Paul Muster '])
            ->assertOk()
            ->assertSee('Paul Muster');
        $this->assertDatabaseHas('persons', ['name' => 'Paul Muster', 'is_active' => true]);

        InventarServer::actingAs($this->mcpUser())
            ->tool(PersonAnlegen::class, ['name' => 'paul muster'])
            ->assertHasErrors(['gibt es schon']);
        $this->assertSame(1, Person::count());
    }

    // ─── Boxen ──────────────────────────────────────────────────────────

    public function test_box_anlegen_mit_und_ohne_raum(): void
    {
        $keller = Room::factory()->create(['name' => 'Keller']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(BoxAnlegen::class, ['name' => 'Werkzeugkiste', 'raum' => 'Keller', 'ort_im_raum' => 'Regal links'])
            ->assertOk()
            ->assertSee("Werkzeugkiste · R{$keller->id} Keller (Regal links)");
        $this->assertDatabaseHas('boxes', ['name' => 'Werkzeugkiste', 'room_id' => $keller->id, 'is_in_inbox' => false]);

        InventarServer::actingAs($this->mcpUser())
            ->tool(BoxAnlegen::class, ['name' => 'Umzugskarton'])
            ->assertOk()
            ->assertSee('Umzugskarton · Inbox');
        $this->assertDatabaseHas('boxes', ['name' => 'Umzugskarton', 'room_id' => null, 'is_in_inbox' => true]);
    }

    public function test_box_umbenennen_aendert_nur_uebergebene_felder(): void
    {
        $box = Box::factory()->create(['name' => 'Kiste', 'location_detail' => 'oben', 'description' => 'alt']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(BoxUmbenennen::class, ['box' => $box->id, 'name' => 'Werkzeugkiste', 'beschreibung' => ''])
            ->assertOk();

        $box->refresh();
        $this->assertSame('Werkzeugkiste', $box->name);
        $this->assertSame('oben', $box->location_detail);
        $this->assertNull($box->description);
    }

    public function test_box_in_raum_stellen_holt_box_aus_der_inbox(): void
    {
        $keller = Room::factory()->create();
        $box = Box::factory()->create(['room_id' => null, 'is_in_inbox' => true]);
        $item = Item::factory()->inBox($box)->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(BoxInRaumStellen::class, ['box' => "B{$box->id}", 'raum' => "R{$keller->id}"])
            ->assertOk()
            ->assertSee('Verschoben (vorher: Inbox)');

        $box->refresh();
        $this->assertSame($keller->id, $box->room_id);
        $this->assertFalse((bool) $box->is_in_inbox);
        $this->assertSame($box->id, $item->refresh()->box_id);
    }

    // ─── Räume und Kategorien ───────────────────────────────────────────

    public function test_raum_anlegen_und_doppelten_ablehnen(): void
    {
        InventarServer::actingAs($this->mcpUser())
            ->tool(RaumAnlegen::class, ['name' => 'Estrich'])
            ->assertOk()
            ->assertSee('Angelegt: R');

        InventarServer::actingAs($this->mcpUser())
            ->tool(RaumAnlegen::class, ['name' => 'estrich'])
            ->assertHasErrors(['gibt es schon']);

        $this->assertSame(1, Room::where('name', 'Estrich')->count());
    }

    public function test_raum_umbenennen(): void
    {
        $raum = Room::factory()->create(['name' => 'Keller', 'description' => 'kalt']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(RaumUmbenennen::class, ['raum' => "R{$raum->id}", 'name' => 'Keller West'])
            ->assertOk();

        $raum->refresh();
        $this->assertSame('Keller West', $raum->name);
        $this->assertSame('kalt', $raum->description);
    }

    public function test_kategorie_anlegen_als_unterkategorie(): void
    {
        $werkzeug = Category::factory()->create(['name' => 'Werkzeug']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(KategorieAnlegen::class, ['name' => 'Akkugeräte', 'oberkategorie' => 'Werkzeug'])
            ->assertOk()
            ->assertSee('Werkzeug › Akkugeräte');

        $this->assertDatabaseHas('categories', ['name' => 'Akkugeräte', 'parent_id' => $werkzeug->id]);
    }

    public function test_kategorie_gleicher_name_nur_unter_gleicher_oberkategorie_abgelehnt(): void
    {
        $werkzeug = Category::factory()->create(['name' => 'Werkzeug']);
        $garten = Category::factory()->create(['name' => 'Garten']);
        Category::factory()->create(['name' => 'Zubehör', 'parent_id' => $werkzeug->id]);

        InventarServer::actingAs($this->mcpUser())
            ->tool(KategorieAnlegen::class, ['name' => 'Zubehör', 'oberkategorie' => $werkzeug->id])
            ->assertHasErrors(['gibt es dort schon']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(KategorieAnlegen::class, ['name' => 'Zubehör', 'oberkategorie' => $garten->id])
            ->assertOk();
    }
}
