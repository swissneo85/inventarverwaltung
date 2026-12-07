<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\InventarServer;
use App\Mcp\Tools\BoxenAuflisten;
use App\Mcp\Tools\DrucklisteAnzeigen;
use App\Mcp\Tools\Druckstatus;
use App\Mcp\Tools\EtikettenDrucken;
use App\Mcp\Tools\GegenstaendeSuchen;
use App\Mcp\Tools\RaeumeAuflisten;
use App\Models\Box;
use App\Models\Item;
use App\Models\PrintAgent;
use App\Models\PrintJob;
use App\Models\PrintListItem;
use App\Models\Room;

/**
 * Phase 3: etiketten-drucken, druckliste-anzeigen, druckstatus und der Filter ohne_etikett.
 */
class EtikettenWerkzeugeTest extends McpTestCase
{
    private function pcOnline(int $band = 24): PrintAgent
    {
        return PrintAgent::create(['name' => 'PC', 'zugelassen_am' => now(), 'last_seen_at' => now(), 'bandbreite' => $band, 'druckerstatus' => "bereit, {$band}mm"]);
    }

    // ─── etiketten-drucken ──────────────────────────────────────────────

    public function test_drei_kennungen_ergeben_einen_streifen_mit_halbschnitten(): void
    {
        $raum = Room::factory()->create(['name' => 'Keller']);
        $box = Box::factory()->create(['name' => 'Kabel', 'room_id' => $raum->id]);
        $item = Item::factory()->inBox($box)->create(['name' => 'Bohrmaschine']);
        $user = $this->mcpUser('editor');

        InventarServer::actingAs($user)
            ->tool(EtikettenDrucken::class, ['kennungen' => ["I{$item->id}", "b{$box->id}", "R{$raum->id}"], 'vorlage' => 'qr_kennung'])
            ->assertOk()
            ->assertSee("3 Etiketten als Auftrag #")
            ->assertSee("I{$item->id}, B{$box->id}, R{$raum->id}")
            ->assertSee('Drucker-PC ist offline')
            ->assertStructuredContentPath('anzahl', 3)
            ->assertStructuredContentPath('agent_online', false);

        $auftrag = PrintJob::with('items')->sole();
        $this->assertSame([PrintJob::PENDING, 'mcp', 'kette', 24, $user->id],
            [$auftrag->status, $auftrag->quelle, $auftrag->schnitt, $auftrag->bandbreite, $auftrag->user_id]);
        $this->assertSame(["I{$item->id}", "B{$box->id}", "R{$raum->id}"], $auftrag->items->pluck('kennung')->all());
        $this->assertNotEmpty($auftrag->items[0]->png_base64);
    }

    public function test_ohne_bandbreite_gilt_das_eingelegte_band(): void
    {
        $this->pcOnline(12);
        $item = Item::factory()->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(EtikettenDrucken::class, ['kennungen' => ["I{$item->id}"]])
            ->assertOk()
            ->assertSee('auf 12-mm-Band')
            ->assertSee('Drucker ist bereit')
            // qr_angaben (Standard) geht auf 12 mm nicht → qr_kennung mit Hinweis
            ->assertStructuredContentPath('auftrag.vorlage', 'qr_kennung');

        $this->assertSame(12, PrintJob::sole()->bandbreite);
    }

    public function test_warnt_wenn_anderes_band_eingelegt_ist(): void
    {
        $this->pcOnline(12);
        $item = Item::factory()->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(EtikettenDrucken::class, ['kennungen' => ["I{$item->id}"], 'bandbreite' => 24])
            ->assertOk()
            ->assertSee('Eingelegt ist 12-mm-Band. Der Auftrag wartet, bis 24-mm-Band eingelegt ist.');
    }

    public function test_unbekannte_kennungen_mit_vorschlaegen_die_gueltigen_werden_gedruckt(): void
    {
        $bohrer = Item::factory()->create(['name' => 'Bohrmaschine']);
        $leiter = Item::factory()->create(['name' => 'Leiter']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(EtikettenDrucken::class, ['kennungen' => ["I{$leiter->id}", 'Bohr', 'I999999', (string) $bohrer->id]])
            ->assertOk()
            ->assertSee('1 Etikett als Auftrag')
            ->assertSee('Nicht gefunden (nicht gedruckt):')
            ->assertSee("«Bohr» – meintest du: I{$bohrer->id} Bohrmaschine?")
            ->assertSee('«I999999»')
            ->assertSee("«{$bohrer->id}» – meintest du: I{$bohrer->id} Bohrmaschine")
            ->assertStructuredContentPath('nicht_gefunden.0.kennung', 'Bohr');

        $this->assertSame(["I{$leiter->id}"], PrintJob::sole()->items()->pluck('kennung')->all());
    }

    public function test_ohne_gueltige_kennung_wird_nichts_gedruckt(): void
    {
        Item::factory()->create(['name' => 'Bohrmaschine']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(EtikettenDrucken::class, ['kennungen' => ['I999999', 'Bohr']])
            ->assertHasErrors(['Nichts gedruckt: keine der Kennungen gefunden.']);

        $this->assertSame(0, PrintJob::count());
    }

    public function test_doppelte_kennungen_nur_einmal(): void
    {
        $item = Item::factory()->create();

        InventarServer::actingAs($this->mcpUser())
            ->tool(EtikettenDrucken::class, ['kennungen' => ["I{$item->id}", "i{$item->id}", " I{$item->id} "]])
            ->assertOk()
            ->assertStructuredContentPath('anzahl', 1);
    }

    public function test_inhaltsvermerk_ersetzt_den_namen(): void
    {
        $box = Box::factory()->create(['name' => 'Box 7']);

        InventarServer::actingAs($this->mcpUser())
            ->tool(EtikettenDrucken::class, ['kennungen' => ["B{$box->id}"], 'inhaltsvermerk' => 'Weihnachtsdeko'])
            ->assertOk();

        $this->assertSame('Weihnachtsdeko', PrintJob::sole()->items()->sole()->override_text);
    }

    public function test_ziel_druckliste_merkt_nur_vor(): void
    {
        $box = Box::factory()->create();
        $item = Item::factory()->create();
        $user = $this->mcpUser();

        InventarServer::actingAs($user)
            ->tool(EtikettenDrucken::class, ['kennungen' => ["B{$box->id}", "I{$item->id}"], 'ziel' => 'druckliste', 'inhaltsvermerk' => 'Kabel'])
            ->assertOk()
            ->assertSee('2 auf die Druckliste gesetzt')
            ->assertStructuredContentPath('druckliste_anzahl', 2);

        InventarServer::actingAs($user)
            ->tool(EtikettenDrucken::class, ['kennungen' => ["B{$box->id}"], 'ziel' => 'druckliste'])
            ->assertOk()
            ->assertSee('0 auf die Druckliste gesetzt (1 schon drauf)');

        $this->assertSame(0, PrintJob::count());
        $this->assertSame(['Kabel', 'Kabel'], PrintListItem::where('user_id', $user->id)->pluck('override_text')->all());
    }

    public function test_aus_druckliste_druckt_die_liste_und_leert_sie(): void
    {
        $user = $this->mcpUser();
        $box = Box::factory()->create();
        $item = Item::factory()->create();
        PrintListItem::create(['user_id' => $user->id, 'art' => 'box', 'ziel_id' => $box->id, 'override_text' => 'Werkzeug']);
        PrintListItem::create(['user_id' => $user->id, 'art' => 'item', 'ziel_id' => $item->id]);
        PrintListItem::create(['user_id' => $user->id, 'art' => 'item', 'ziel_id' => 999999]); // gelöscht
        $andere = $this->mcpUser();
        PrintListItem::create(['user_id' => $andere->id, 'art' => 'box', 'ziel_id' => $box->id]);

        InventarServer::actingAs($user)
            ->tool(EtikettenDrucken::class, ['aus_druckliste' => true])
            ->assertOk()
            ->assertStructuredContentPath('anzahl', 2);

        $auftrag = PrintJob::with('items')->sole();
        $this->assertSame(["B{$box->id}", "I{$item->id}"], $auftrag->items->pluck('kennung')->all());
        $this->assertSame('Werkzeug', $auftrag->items[0]->override_text);
        $this->assertSame(0, PrintListItem::where('user_id', $user->id)->count());
        $this->assertSame(1, PrintListItem::where('user_id', $andere->id)->count());
    }

    public function test_leere_druckliste_und_falsche_kombinationen(): void
    {
        $user = $this->mcpUser();

        InventarServer::actingAs($user)->tool(EtikettenDrucken::class, ['aus_druckliste' => true])
            ->assertHasErrors(['Die Druckliste ist leer.']);
        InventarServer::actingAs($user)->tool(EtikettenDrucken::class, ['aus_druckliste' => true, 'kennungen' => ['I1']])
            ->assertHasErrors();
        InventarServer::actingAs($user)->tool(EtikettenDrucken::class, [])
            ->assertHasErrors(['Bitte kennungen angeben']);
        InventarServer::actingAs($user)->tool(EtikettenDrucken::class, ['kennungen' => ['I1'], 'bandbreite' => 9])
            ->assertHasErrors(['Bandbreite nicht unterstützt']);

        $this->assertSame(0, PrintJob::count());
    }

    // ─── Rechte ─────────────────────────────────────────────────────────

    public function test_drucken_und_druckliste_ab_editor_status_fuer_alle(): void
    {
        InventarServer::actingAs($this->mcpUser('viewer'))->tools()
            ->assertRegistered([Druckstatus::class])
            ->assertNotRegistered([EtikettenDrucken::class, DrucklisteAnzeigen::class]);

        InventarServer::actingAs($this->mcpUser('editor'))->tools()
            ->assertRegistered([Druckstatus::class, EtikettenDrucken::class, DrucklisteAnzeigen::class]);

        $item = Item::factory()->create();
        InventarServer::actingAs($this->mcpUser('viewer'))
            ->tool(EtikettenDrucken::class, ['kennungen' => ["I{$item->id}"]])
            ->assertHasErrors();
        $this->assertSame(0, PrintJob::count());
    }

    public function test_namen_und_annotationen(): void
    {
        $this->assertSame(['etiketten-drucken', 'druckliste-anzeigen', 'druckstatus'],
            [app(EtikettenDrucken::class)->name(), app(DrucklisteAnzeigen::class)->name(), app(Druckstatus::class)->name()]);

        $this->assertTrue(app(DrucklisteAnzeigen::class)->toArray()['annotations']['readOnlyHint']);
        $this->assertTrue(app(Druckstatus::class)->toArray()['annotations']['readOnlyHint']);
        $this->assertArrayNotHasKey('readOnlyHint', app(EtikettenDrucken::class)->toArray()['annotations']);
    }

    // ─── druckliste-anzeigen ────────────────────────────────────────────

    public function test_druckliste_anzeigen(): void
    {
        $user = $this->mcpUser();
        $box = Box::factory()->create(['name' => 'Kabelkiste', 'etikett_gedruckt_am' => '2026-11-01 10:00:00']);
        PrintListItem::create(['user_id' => $user->id, 'art' => 'box', 'ziel_id' => $box->id, 'override_text' => 'Kabel']);

        InventarServer::actingAs($user)->tool(DrucklisteAnzeigen::class)
            ->assertOk()
            ->assertSee("B{$box->id} Kabelkiste · Text «Kabel» · Etikett schon gedruckt am 2026-11-01");

        InventarServer::actingAs($this->mcpUser())->tool(DrucklisteAnzeigen::class)
            ->assertSee('Die Druckliste ist leer.');
    }

    // ─── druckstatus ────────────────────────────────────────────────────

    public function test_druckstatus_offline_mit_wartenden_auftraegen(): void
    {
        $item = Item::factory()->create();
        $user = $this->mcpUser();
        InventarServer::actingAs($user)->tool(EtikettenDrucken::class, ['kennungen' => ["I{$item->id}"], 'bandbreite' => 12]);

        InventarServer::actingAs($this->mcpUser('viewer'))->tool(Druckstatus::class)
            ->assertOk()
            ->assertSee('Drucker offline (Druck-Agent hat sich noch nie gemeldet)')
            ->assertSee('Wartend: 1 auf 12-mm-Band')
            ->assertSee('wartet · 1 Etiketten · 12 mm · qr_kennung · Claude')
            ->assertStructuredContentPath('agent.online', false);
    }

    public function test_druckstatus_online_und_einzelner_auftrag(): void
    {
        $this->pcOnline(24);
        $auftrag = PrintJob::create(['quelle' => 'web', 'bandbreite' => 24, 'vorlage' => 'nur_qr', 'status' => PrintJob::FAILED, 'fehler' => 'Band leer']);
        $auftrag->items()->create(['position' => 1, 'kennung' => 'I5', 'breite_px' => 10, 'hoehe_px' => 10, 'png_base64' => 'x']);

        InventarServer::actingAs($this->mcpUser('viewer'))->tool(Druckstatus::class)
            ->assertSee('Drucker online, 24-mm-Band eingelegt (bereit, 24mm)');

        InventarServer::actingAs($this->mcpUser('viewer'))->tool(Druckstatus::class, ['auftrag' => $auftrag->id])
            ->assertOk()
            ->assertSee("#{$auftrag->id} fehlgeschlagen")
            ->assertSee('Fehler: Band leer')
            ->assertSee('Etiketten: I5');

        InventarServer::actingAs($this->mcpUser('viewer'))->tool(Druckstatus::class, ['auftrag' => 999999])
            ->assertHasErrors(['Druckauftrag #999999 nicht gefunden']);
    }

    // ─── Filter ohne_etikett ────────────────────────────────────────────

    public function test_filter_ohne_etikett(): void
    {
        $raum = Room::factory()->create(['name' => 'Ohne']);
        $raumMit = Room::factory()->create(['name' => 'Mit', 'etikett_gedruckt_am' => now()]);
        $box = Box::factory()->create(['name' => 'Box ohne', 'room_id' => $raum->id]);
        Box::factory()->create(['name' => 'Box mit', 'room_id' => $raum->id, 'etikett_gedruckt_am' => now()]);
        Item::factory()->inRoom($raum)->create(['name' => 'Hammer ohne']);
        Item::factory()->inRoom($raum)->create(['name' => 'Zange mit', 'etikett_gedruckt_am' => now()]);
        $user = $this->mcpUser('viewer');

        InventarServer::actingAs($user)->tool(GegenstaendeSuchen::class, ['ohne_etikett' => true])
            ->assertSee('Hammer ohne')->assertDontSee('Zange mit');
        InventarServer::actingAs($user)->tool(BoxenAuflisten::class, ['ohne_etikett' => true])
            ->assertSee('Box ohne')->assertDontSee('Box mit');
        InventarServer::actingAs($user)->tool(RaeumeAuflisten::class, ['ohne_etikett' => true])
            ->assertSee("R{$raum->id} Ohne")->assertDontSee("R{$raumMit->id} Mit");

        // Ohne Filter: alles
        InventarServer::actingAs($user)->tool(GegenstaendeSuchen::class)->assertSee(['Hammer ohne', 'Zange mit']);
    }
}
