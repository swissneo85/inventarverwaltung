<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\InventarServer;
use App\Mcp\Tools\AusgelieheneAnzeigen;
use App\Mcp\Tools\BoxAnzeigen;
use App\Mcp\Tools\BoxenAuflisten;
use App\Mcp\Tools\DokumenteAnzeigen;
use App\Mcp\Tools\GegenstaendeSuchen;
use App\Mcp\Tools\GegenstandAnzeigen;
use App\Mcp\Tools\InboxAnzeigen;
use App\Mcp\Tools\KategorienAuflisten;
use App\Mcp\Tools\PersonenAuflisten;
use App\Mcp\Tools\RaeumeAuflisten;
use App\Mcp\Tools\RaumAnzeigen;
use App\Models\Box;
use App\Models\Category;
use App\Models\Item;
use App\Models\ItemDocument;
use App\Models\Room;
use Database\Factories\PersonFactory;

/**
 * Schritt 6: lesende Werkzeuge.
 */
class LesendeWerkzeugeTest extends McpTestCase
{
    private const LESEND = [
        GegenstaendeSuchen::class, GegenstandAnzeigen::class, DokumenteAnzeigen::class,
        AusgelieheneAnzeigen::class, InboxAnzeigen::class, BoxenAuflisten::class, BoxAnzeigen::class,
        RaeumeAuflisten::class, RaumAnzeigen::class, KategorienAuflisten::class, PersonenAuflisten::class,
    ];

    // ─── Allgemein ──────────────────────────────────────────────────────

    public function test_alle_lesenden_werkzeuge_sind_fuer_jede_rolle_sichtbar_und_als_nur_lesend_markiert(): void
    {
        foreach (['viewer', 'editor', 'admin'] as $rolle) {
            InventarServer::actingAs($this->mcpUser($rolle))->tools()->assertRegistered(self::LESEND);
        }

        foreach (self::LESEND as $klasse) {
            $annotationen = (new $klasse)->toArray()['annotations'];
            $this->assertTrue($annotationen['readOnlyHint'], $klasse);
            $this->assertTrue($annotationen['idempotentHint'], $klasse);
            $this->assertFalse($annotationen['openWorldHint'], $klasse);
            $this->assertArrayNotHasKey('destructiveHint', $annotationen, $klasse);
        }
    }

    public function test_werkzeugnamen_halten_die_mcp_regeln_ein(): void
    {
        foreach (self::LESEND as $klasse) {
            $this->assertMatchesRegularExpression('/^[a-z0-9-]+$/', (new $klasse)->name(), $klasse);
        }
    }

    // ─── gegenstaende-suchen ────────────────────────────────────────────

    public function test_suche_nach_text_liefert_kompakte_zeile(): void
    {
        $keller = Room::factory()->create(['name' => 'Keller']);
        $box = Box::factory()->create(['name' => 'Werkzeugkiste', 'room_id' => $keller->id]);
        $kat = Category::factory()->create(['name' => 'Werkzeug']);
        $bohrer = Item::factory()->inBox($box)->create([
            'name' => 'Bohrmaschine', 'brand' => 'Bosch', 'model' => 'PSB 18', 'category_id' => $kat->id,
        ]);
        Item::factory()->inRoom($keller)->create(['name' => 'Zelt']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeSuchen::class, ['text' => 'bohr'])
            ->assertOk()
            ->assertSee("I{$bohrer->id} Bohrmaschine · Bosch PSB 18 · Werkzeug · B{$box->id} Werkzeugkiste → R{$keller->id} Keller")
            ->assertSee('Seite 1 von 1 (1 Treffer)')
            ->assertDontSee('Zelt')
            ->assertStructuredContentPath('total', 1)
            ->assertStructuredContentPath('treffer.0.id', "I{$bohrer->id}");
    }

    public function test_suche_im_raum_schliesst_boxen_und_zubehoer_ein(): void
    {
        $keller = Room::factory()->create(['name' => 'Keller']);
        $box = Box::factory()->create(['room_id' => $keller->id]);
        $lose = Item::factory()->inRoom($keller)->create(['name' => 'Leiter']);
        $inBox = Item::factory()->inBox($box)->create(['name' => 'Bohrmaschine']);
        $zubehoer = Item::factory()->accessoryOf($inBox)->create(['name' => 'Bohrerset']);
        Item::factory()->inRoom(Room::factory()->create())->create(['name' => 'Anderswo']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeSuchen::class, ['raum' => 'Keller'])
            ->assertOk()
            ->assertSee(['Leiter', 'Bohrmaschine', 'Bohrerset'])
            ->assertDontSee('Anderswo')
            ->assertStructuredContentPath('total', 3);
    }

    public function test_suche_nach_kategorie_schliesst_unterkategorien_ein(): void
    {
        $haupt = Category::factory()->create(['name' => 'Elektronik']);
        $unter = Category::factory()->create(['name' => 'Kabel', 'parent_id' => $haupt->id]);
        Item::factory()->create(['name' => 'USB-Kabel', 'category_id' => $unter->id]);
        Item::factory()->create(['name' => 'Laptop', 'category_id' => $haupt->id]);
        Item::factory()->create(['name' => 'Zelt']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeSuchen::class, ['kategorie' => 'elektronik'])
            ->assertSee(['USB-Kabel', 'Laptop'])
            ->assertDontSee('Zelt');
    }

    public function test_suche_findet_standardmaessig_nur_aktive_und_mit_status_alle_alles(): void
    {
        Item::factory()->create(['name' => 'Altes Velo', 'status' => 'verkauft']);
        Item::factory()->create(['name' => 'Neues Velo']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeSuchen::class, ['text' => 'Velo'])
            ->assertSee('Neues Velo')->assertDontSee('Altes Velo');

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeSuchen::class, ['text' => 'Velo', 'status' => ['alle']])
            ->assertSee(['Neues Velo', 'Altes Velo', 'Status: verkauft']);
    }

    public function test_suche_blaettert_seitenweise(): void
    {
        foreach (range(1, 5) as $n) {
            Item::factory()->create(['name' => "Schraube {$n}"]);
        }

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeSuchen::class, ['text' => 'Schraube', 'pro_seite' => 2, 'seite' => 3])
            ->assertSee('Seite 3 von 3 (5 Treffer)')
            ->assertSee('Schraube 5')
            ->assertDontSee('Schraube 1');

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeSuchen::class, ['text' => 'Schraube', 'pro_seite' => 2, 'seite' => 9])
            ->assertHasErrors(['Seite 9 gibt es nicht. Es gibt 3 Seiten.']);
    }

    public function test_suche_ohne_treffer(): void
    {
        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeSuchen::class, ['text' => 'gibtsnicht'])
            ->assertOk()
            ->assertSee('Keine Gegenstände gefunden.');
    }

    public function test_suche_validiert_parameter(): void
    {
        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeSuchen::class, ['pro_seite' => 500])
            ->assertHasErrors();

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeSuchen::class, ['status' => ['kaputt']])
            ->assertHasErrors(['Ungültiger Status.']);
    }

    public function test_suche_meldet_unbekannten_oder_mehrdeutigen_raum(): void
    {
        Room::factory()->create(['name' => 'Keller links']);
        Room::factory()->create(['name' => 'Keller rechts']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeSuchen::class, ['raum' => 'Estrich'])
            ->assertHasErrors(['Raum «Estrich» nicht gefunden.']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeSuchen::class, ['raum' => 'Keller'])
            ->assertHasErrors()
            ->assertSee(['ist nicht eindeutig', 'Keller links', 'Keller rechts']);
    }

    public function test_genauer_name_geht_vor_teiltreffer(): void
    {
        $keller = Room::factory()->create(['name' => 'Keller']);
        Room::factory()->create(['name' => 'Kellerabteil']);
        Item::factory()->inRoom($keller)->create(['name' => 'Leiter']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstaendeSuchen::class, ['raum' => 'keller'])
            ->assertOk()
            ->assertSee('Leiter');
    }

    public function test_viewer_findet_nur_gegenstaende_erlaubter_kategorien(): void
    {
        $erlaubt = Category::factory()->create();
        $gesperrt = Category::factory()->create();
        Item::factory()->create(['name' => 'Sichtbar', 'category_id' => $erlaubt->id]);
        Item::factory()->create(['name' => 'Geheim', 'category_id' => $gesperrt->id]);

        $viewer = $this->mcpUser('viewer');
        $viewer->categoryPermissions()->attach($erlaubt->id);

        InventarServer::actingAs($viewer)
            ->tool(GegenstaendeSuchen::class, [])
            ->assertSee('Sichtbar')
            ->assertDontSee('Geheim');
    }

    // ─── gegenstand-anzeigen ────────────────────────────────────────────

    public function test_gegenstand_anzeigen_zeigt_alle_angaben(): void
    {
        $keller = Room::factory()->create(['name' => 'Keller']);
        $person = PersonFactory::new()->create(['name' => 'Anna']);
        $item = Item::factory()->inRoom($keller)->create([
            'name' => 'Bohrmaschine', 'brand' => 'Bosch', 'serial_number' => 'SN-123',
            'purchase_price' => 129.90, 'loaned_to_person_id' => $person->id,
        ]);
        $zubehoer = Item::factory()->accessoryOf($item)->create(['name' => 'Bohrerset']);
        ItemDocument::create(['item_id' => $item->id, 'type' => 'quittung', 'name' => 'Quittung.pdf',
            'file_path' => 'documents/x.pdf', 'mime_type' => 'application/pdf', 'file_size' => 204800]);

        InventarServer::actingAs($this->mcpUser('admin', ['kaufpreis_sichtbar' => true]))
            ->tool(GegenstandAnzeigen::class, ['gegenstand' => "I{$item->id}"])
            ->assertOk()
            ->assertSee(["I{$item->id} Bohrmaschine", 'Seriennummer: SN-123', 'Ausgeliehen an: Anna',
                "Standort: R{$keller->id} Keller", 'Kaufpreis: 129.9', "I{$zubehoer->id} Bohrerset",
                'Quittung: Quittung.pdf (200 KB)', 'Fotos: keine'])
            ->assertStructuredContentPath('kaufpreis', 129.9);
    }

    public function test_gegenstand_anzeigen_nimmt_auch_die_blosse_zahl(): void
    {
        $item = Item::factory()->create(['name' => 'Zelt']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstandAnzeigen::class, ['gegenstand' => (string) $item->id])
            ->assertOk()
            ->assertSee('Zelt')
            ->assertSee('Liegt in der Inbox');
    }

    public function test_kaufpreis_ist_ohne_berechtigung_ausgeblendet(): void
    {
        $item = Item::factory()->create(['purchase_price' => 999]);

        InventarServer::actingAs($this->mcpUser('editor', ['kaufpreis_sichtbar' => false]))
            ->tool(GegenstandAnzeigen::class, ['gegenstand' => $item->id])
            ->assertOk()
            ->assertDontSee('Kaufpreis')
            ->assertDontSee('999')
            ->assertStructuredContentMissingPath('kaufpreis');
    }

    public function test_gegenstand_einer_gesperrten_kategorie_gilt_als_nicht_gefunden(): void
    {
        $erlaubt = Category::factory()->create();
        $item = Item::factory()->create(['category_id' => Category::factory()->create()->id]);
        $viewer = $this->mcpUser('viewer');
        $viewer->categoryPermissions()->attach($erlaubt->id);

        InventarServer::actingAs($viewer)
            ->tool(GegenstandAnzeigen::class, ['gegenstand' => "I{$item->id}"])
            ->assertHasErrors()
            ->assertSee("Gegenstand «I{$item->id}» nicht gefunden.");
    }

    public function test_gegenstand_anzeigen_ohne_oder_mit_unbekannter_kennung(): void
    {
        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstandAnzeigen::class, [])
            ->assertHasErrors();

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstandAnzeigen::class, ['gegenstand' => 'I999'])
            ->assertHasErrors()
            ->assertSee('nicht gefunden');

        InventarServer::actingAs($this->mcpUser())
            ->tool(GegenstandAnzeigen::class, ['gegenstand' => 'Bohrmaschine'])
            ->assertHasErrors()
            ->assertSee('gegenstaende-suchen');
    }

    public function test_zubehoer_aus_gesperrter_kategorie_wird_nicht_gezeigt(): void
    {
        $erlaubt = Category::factory()->create();
        $item = Item::factory()->create(['category_id' => $erlaubt->id]);
        Item::factory()->accessoryOf($item)->create(['name' => 'Geheimes Zubehör', 'category_id' => Category::factory()->create()->id]);
        $viewer = $this->mcpUser('viewer');
        $viewer->categoryPermissions()->attach($erlaubt->id);

        InventarServer::actingAs($viewer)
            ->tool(GegenstandAnzeigen::class, ['gegenstand' => $item->id])
            ->assertOk()
            ->assertDontSee('Geheimes Zubehör');
    }

    // ─── dokumente-anzeigen ─────────────────────────────────────────────

    public function test_dokumente_anzeigen(): void
    {
        $item = Item::factory()->create(['name' => 'Kaffeemaschine']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(DokumenteAnzeigen::class, ['gegenstand' => $item->id])
            ->assertSee('hat keine Dokumente');

        ItemDocument::create(['item_id' => $item->id, 'type' => 'anleitung', 'name' => 'Anleitung.pdf',
            'file_path' => 'documents/a.pdf', 'mime_type' => 'application/pdf', 'file_size' => 3 * 1048576]);

        InventarServer::actingAs($this->mcpUser())
            ->tool(DokumenteAnzeigen::class, ['gegenstand' => $item->id])
            ->assertSee('Bedienungsanleitung: Anleitung.pdf (3.0 MB')
            ->assertStructuredContentPath('dokumente.0.name', 'Anleitung.pdf');
    }

    // ─── ausgeliehene-anzeigen ──────────────────────────────────────────

    public function test_ausgeliehene_anzeigen_alle_und_pro_person(): void
    {
        $anna = PersonFactory::new()->create(['name' => 'Anna']);
        $ben = PersonFactory::new()->create(['name' => 'Ben']);
        Item::factory()->create(['name' => 'Zelt', 'loaned_to_person_id' => $anna->id]);
        Item::factory()->create(['name' => 'Leiter', 'loaned_to_person_id' => $ben->id]);
        Item::factory()->create(['name' => 'Daheim']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(AusgelieheneAnzeigen::class)
            ->assertSee(['2 ausgeliehen', 'Zelt', 'ausgeliehen an Anna', 'Leiter'])
            ->assertDontSee('Daheim');

        InventarServer::actingAs($this->mcpUser())
            ->tool(AusgelieheneAnzeigen::class, ['person' => 'anna'])
            ->assertSee('Zelt')
            ->assertDontSee('Leiter');

        InventarServer::actingAs($this->mcpUser())
            ->tool(AusgelieheneAnzeigen::class, ['person' => 'Clara'])
            ->assertHasErrors(['Person «Clara» nicht gefunden.']);
    }

    // ─── inbox-anzeigen ─────────────────────────────────────────────────

    public function test_inbox_anzeigen_neueste_zuerst_mit_boxen(): void
    {
        $alt = Item::factory()->create(['name' => 'Altes Foto', 'created_at' => now()->subDay()]);
        $neu = Item::factory()->create(['name' => 'Schnellerfassung', 'created_at' => now()]);
        Item::factory()->inRoom(Room::factory()->create())->create(['name' => 'Einsortiert']);
        Box::factory()->inInbox()->create(['name' => 'Umzugskarton']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(InboxAnzeigen::class)
            ->assertOk()
            ->assertSee(['Seite 1 von 1 (2 Einträge)', "I{$neu->id} Schnellerfassung", '0 Fotos', 'Boxen in der Inbox:', 'Umzugskarton'])
            ->assertDontSee('Einsortiert')
            ->assertStructuredContentPath('gegenstaende.0.id', "I{$neu->id}")
            ->assertStructuredContentPath('gegenstaende.1.id', "I{$alt->id}");
    }

    public function test_leere_inbox(): void
    {
        InventarServer::actingAs($this->mcpUser())
            ->tool(InboxAnzeigen::class)
            ->assertSee('Keine Gegenstände in der Inbox.');
    }

    // ─── Boxen ──────────────────────────────────────────────────────────

    public function test_boxen_auflisten_mit_filter(): void
    {
        $keller = Room::factory()->create(['name' => 'Keller']);
        $kiste = Box::factory()->create(['name' => 'Werkzeugkiste', 'room_id' => $keller->id, 'location_detail' => 'Regal 2']);
        Item::factory()->inBox($kiste)->count(2)->create();
        Item::factory()->inBox($kiste)->create(['status' => 'entsorgt']);
        Box::factory()->create(['name' => 'Weihnachtsdeko']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(BoxenAuflisten::class, ['raum' => "R{$keller->id}"])
            ->assertSee("B{$kiste->id} Werkzeugkiste · R{$keller->id} Keller (Regal 2) · 2 Gegenstände")
            ->assertDontSee('Weihnachtsdeko');

        InventarServer::actingAs($this->mcpUser())
            ->tool(BoxenAuflisten::class, ['text' => 'deko'])
            ->assertSee('Weihnachtsdeko')
            ->assertDontSee('Werkzeugkiste');
    }

    public function test_box_anzeigen_mit_inhalt(): void
    {
        $box = Box::factory()->create(['name' => 'Werkzeugkiste', 'box_type' => 'Kiste', 'description' => 'Rote Kiste']);
        $bohrer = Item::factory()->inBox($box)->create(['name' => 'Bohrmaschine', 'brand' => 'Bosch']);
        Item::factory()->accessoryOf($bohrer)->count(2)->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(BoxAnzeigen::class, ['box' => 'werkzeugkiste'])
            ->assertOk()
            ->assertSee(["B{$box->id} Werkzeugkiste", 'Typ: Kiste', 'Beschreibung: Rote Kiste',
                "I{$bohrer->id} Bohrmaschine · Bosch · 2 Zubehör", '(1 Gegenstände)'])
            ->assertStructuredContentPath('inhalt.0.zubehoer', 2);
    }

    public function test_leere_box_und_unbekannte_box(): void
    {
        $box = Box::factory()->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(BoxAnzeigen::class, ['box' => $box->id])
            ->assertSee('Die Box ist leer.');

        InventarServer::actingAs($this->mcpUser())
            ->tool(BoxAnzeigen::class, ['box' => 'B999'])
            ->assertHasErrors(['Box «B999» nicht gefunden.']);
    }

    // ─── Räume ──────────────────────────────────────────────────────────

    public function test_raum_anzeigen_mit_boxen_und_losen_gegenstaenden(): void
    {
        $keller = Room::factory()->create(['name' => 'Keller', 'description' => 'Unten']);
        $box = Box::factory()->create(['name' => 'Werkzeugkiste', 'room_id' => $keller->id]);
        Item::factory()->inBox($box)->create(['name' => 'In der Kiste']);
        $leiter = Item::factory()->inRoom($keller)->create(['name' => 'Leiter']);
        Item::factory()->accessoryOf($leiter)->create(['name' => 'Leiterhaken']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(RaumAnzeigen::class, ['raum' => 'keller'])
            ->assertOk()
            ->assertSee(["R{$keller->id} Keller", 'Beschreibung: Unten', "B{$box->id} Werkzeugkiste · 1 Gegenstände",
                "I{$leiter->id} Leiter · 1 Zubehör"])
            ->assertDontSee(['In der Kiste', 'Leiterhaken']);
    }

    // ─── Kategorien und Personen ────────────────────────────────────────

    public function test_kategorien_als_baum_mit_anzahl(): void
    {
        $haupt = Category::factory()->create(['name' => 'Elektronik']);
        $unter = Category::factory()->create(['name' => 'Kabel', 'parent_id' => $haupt->id]);
        Item::factory()->count(2)->create(['category_id' => $unter->id]);

        InventarServer::actingAs($this->mcpUser())
            ->tool(KategorienAuflisten::class)
            ->assertSee(["- {$haupt->id} Elektronik (0)", "  - {$unter->id} Kabel (2)"])
            ->assertStructuredContentPath('kategorien.0.unterkategorien.0.name', 'Kabel');
    }

    public function test_viewer_sieht_nur_erlaubte_kategorien(): void
    {
        $erlaubt = Category::factory()->create(['name' => 'Spielzeug']);
        Category::factory()->create(['name' => 'Werkzeug']);
        $viewer = $this->mcpUser('viewer');
        $viewer->categoryPermissions()->attach($erlaubt->id);

        InventarServer::actingAs($viewer)
            ->tool(KategorienAuflisten::class)
            ->assertSee('Spielzeug')
            ->assertDontSee('Werkzeug');
    }

    public function test_personen_auflisten_nur_aktive(): void
    {
        PersonFactory::new()->create(['name' => 'Anna']);
        PersonFactory::new()->create(['name' => 'Ehemalig', 'is_active' => false]);

        InventarServer::actingAs($this->mcpUser())
            ->tool(PersonenAuflisten::class)
            ->assertSee('Anna')
            ->assertDontSee('Ehemalig');
    }

    // ─── Über HTTP ──────────────────────────────────────────────────────

    public function test_werkzeugliste_ueber_http_enthaelt_alle_lesenden_werkzeuge(): void
    {
        \Laravel\Passport\Passport::actingAs($this->mcpUser('viewer'), ['mcp:use'], 'api');

        $namen = collect($this->postJson(self::MCP.'/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertOk()->json('result.tools'))->pluck('name')->all();

        foreach (self::LESEND as $klasse) {
            $this->assertContains((new $klasse)->name(), $namen);
        }
    }
}
