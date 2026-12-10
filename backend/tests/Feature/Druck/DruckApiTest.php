<?php

namespace Tests\Feature\Druck;

use App\Models\Box;
use App\Models\Item;
use App\Models\PrintAgent;
use App\Models\PrintJob;
use App\Models\PrintListItem;
use App\Models\Room;
use Tests\TestCase;

class DruckApiTest extends TestCase
{
    public function test_viewer_sieht_status_darf_aber_nicht_drucken(): void
    {
        $this->actingAsRole('viewer');
        $item = Item::factory()->create();

        $this->getJson('/api/print/status')->assertOk()->assertJsonPath('data.agent.online', false);
        $this->postJson('/api/print/list', ['eintraege' => [['art' => 'item', 'id' => $item->id]]])->assertForbidden();
        $this->postJson('/api/print/jobs', ['vorlage' => 'nur_qr', 'bandbreite' => 24, 'eintraege' => [['art' => 'item', 'id' => $item->id]]])->assertForbidden();
    }

    public function test_status_zeigt_agent_online_und_band(): void
    {
        $this->actingAsRole('viewer');
        PrintAgent::create(['name' => 'PC', 'zugelassen_am' => now(), 'last_seen_at' => now(), 'bandbreite' => 12, 'version' => '1.0.0']);

        $this->getJson('/api/print/status')->assertOk()
            ->assertJsonPath('data.agent.online', true)
            ->assertJsonPath('data.agent.bandbreite', 12)
            ->assertJsonPath('data.standard_bandbreite', 12)
            ->assertJsonPath('data.bandbreiten', [9, 12, 18, 24]);
    }

    public function test_agent_mit_altem_heartbeat_ist_offline(): void
    {
        $this->actingAsRole('viewer');
        PrintAgent::create(['name' => 'PC', 'zugelassen_am' => now(), 'last_seen_at' => now()->subMinutes(5), 'bandbreite' => 24]);

        $this->getJson('/api/print/status')->assertJsonPath('data.agent.online', false);
    }

    public function test_druckliste_sammeln_doppelte_ignorieren_override_setzen(): void
    {
        $user = $this->actingAsRole('editor');
        $item = Item::factory()->create(['name' => 'Bohrmaschine']);
        $box = Box::factory()->create(['name' => 'Werkzeugkiste']);
        $raum = Room::factory()->create(['name' => 'Keller']);

        $this->postJson('/api/print/list', ['eintraege' => [
            ['art' => 'item', 'id' => $item->id],
            ['art' => 'box', 'id' => $box->id],
            ['art' => 'room', 'id' => $raum->id],
        ]])->assertOk()->assertJsonCount(3, 'data');

        $this->postJson('/api/print/list', ['eintraege' => [['art' => 'item', 'id' => $item->id]]])
            ->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('message', 'Schon auf der Druckliste');

        $liste = $this->getJson('/api/print/list')->assertOk()->json('data');
        $this->assertSame(["I{$item->id}", "B{$box->id}", "R{$raum->id}"], array_column($liste, 'kennung'));
        $this->assertSame('Werkzeugkiste', $liste[1]['standard_text']);

        $this->patchJson("/api/print/list/{$liste[1]['id']}", ['override_text' => 'Schrauben'])
            ->assertOk()->assertJsonPath('data.1.override_text', 'Schrauben');

        // Fremde Einträge sind nicht erreichbar
        $fremd = PrintListItem::create(['user_id' => $this->actingAsRole('editor')->id, 'art' => 'room', 'ziel_id' => $raum->id]);
        \Laravel\Sanctum\Sanctum::actingAs($user, ['*']);
        $this->deleteJson("/api/print/list/{$fremd->id}")->assertNotFound();

        $this->deleteJson('/api/print/list')->assertOk();
        $this->assertSame(1, PrintListItem::count());
    }

    public function test_unbekannter_eintrag_gibt_404(): void
    {
        $this->actingAsRole('editor');

        $this->postJson('/api/print/list', ['eintraege' => [['art' => 'box', 'id' => 999]]])
            ->assertNotFound()->assertJsonPath('message', 'B999 nicht gefunden.');
    }

    public function test_vorschau_liefert_pngs_und_hinweis_bei_12_mm(): void
    {
        $this->actingAsRole('editor');
        $item = Item::factory()->create();

        $res = $this->postJson('/api/print/preview', [
            'vorlage' => 'qr_angaben',
            'bandbreite' => 12,
            'eintraege' => [['art' => 'item', 'id' => $item->id]],
        ])->assertOk();

        $res->assertJsonPath('data.vorlage', 'qr_kennung')
            ->assertJsonPath('data.etiketten.0.kennung', "I{$item->id}")
            ->assertJsonPath('data.etiketten.0.hoehe_px', 70);
        $this->assertStringStartsWith('data:image/png;base64,', $res->json('data.etiketten.0.bild'));
        $this->assertStringContainsString('12-mm-Band', $res->json('data.hinweise.0'));
    }

    public function test_vorschau_mit_falscher_bandbreite_ist_ungueltig(): void
    {
        $this->actingAsRole('editor');
        $item = Item::factory()->create();

        $this->postJson('/api/print/preview', ['vorlage' => 'nur_qr', 'bandbreite' => 6, 'eintraege' => [['art' => 'item', 'id' => $item->id]]])
            ->assertUnprocessable()->assertJsonValidationErrors('bandbreite');
    }

    public function test_drucken_legt_auftrag_an_und_leert_die_liste(): void
    {
        $user = $this->actingAsRole('editor');
        $a = Item::factory()->create();
        $b = Box::factory()->create();
        $rest = Room::factory()->create();
        foreach ([['item', $a->id], ['box', $b->id], ['room', $rest->id]] as [$art, $id]) {
            PrintListItem::create(['user_id' => $user->id, 'art' => $art, 'ziel_id' => $id]);
        }

        $res = $this->postJson('/api/print/jobs', [
            'vorlage' => 'qr_kennung',
            'bandbreite' => 18,
            'aus_liste' => true,
            'eintraege' => [
                ['art' => 'item', 'id' => $a->id],
                ['art' => 'box', 'id' => $b->id, 'override_text' => 'Kabel'],
            ],
        ])->assertCreated();

        $res->assertJsonPath('data.agent_online', false)
            ->assertJsonPath('data.auftrag.anzahl', 2)
            ->assertJsonPath('data.auftrag.kennungen', ["I{$a->id}", "B{$b->id}"]);
        $this->assertStringContainsString('Warteschlange', $res->json('message'));

        $auftrag = PrintJob::with('items')->sole();
        $this->assertSame('pending', $auftrag->status);
        $this->assertSame('web', $auftrag->quelle);
        $this->assertSame('kette', $auftrag->schnitt);
        $this->assertSame(18, $auftrag->bandbreite);
        $this->assertSame([1, 2], $auftrag->items->pluck('position')->all());
        $this->assertSame('Kabel', $auftrag->items[1]->override_text);
        $this->assertSame(112, $auftrag->items[0]->hoehe_px);
        $this->assertStringStartsWith("\x89PNG", base64_decode($auftrag->items[0]->png_base64));

        // Nur die gedruckten Einträge verlassen die Liste
        $this->assertSame([$rest->id], PrintListItem::pluck('ziel_id')->all());
    }

    public function test_einzeldruck_ohne_liste_laesst_liste_stehen(): void
    {
        $user = $this->actingAsRole('editor');
        $item = Item::factory()->create();
        PrintListItem::create(['user_id' => $user->id, 'art' => 'item', 'ziel_id' => $item->id]);
        PrintAgent::create(['name' => 'PC', 'zugelassen_am' => now(), 'last_seen_at' => now(), 'bandbreite' => 24]);

        $this->postJson('/api/print/jobs', ['vorlage' => 'nur_qr', 'bandbreite' => 24, 'eintraege' => [['art' => 'item', 'id' => $item->id]]])
            ->assertCreated()
            ->assertJsonPath('data.agent_online', true)
            ->assertJsonPath('data.auftrag.anzahl', 1);

        $this->assertSame(1, PrintListItem::count());
    }

    public function test_teststreifen_hat_drei_ruhezonen_und_nur_qr(): void
    {
        $this->actingAsRole('editor');

        $this->postJson('/api/print/test', ['bandbreite' => 12])->assertCreated();

        $auftrag = PrintJob::with('items')->sole();
        $this->assertSame('test', $auftrag->vorlage);
        $this->assertSame(['RZ 0', 'RZ 1', 'RZ 2', null], $auftrag->items->pluck('override_text')->all());
        $this->assertSame(['I145', 'I145', 'I145', 'I145'], $auftrag->items->pluck('kennung')->all());
    }

    public function test_teststreifen_auf_9_mm(): void
    {
        $this->actingAsRole('editor');

        $this->postJson('/api/print/test', ['bandbreite' => 9])->assertCreated();

        $auftrag = PrintJob::with('items')->sole();
        $this->assertSame(9, $auftrag->bandbreite);
        $this->assertSame([50, 50, 50, 50], $auftrag->items->pluck('hoehe_px')->all());
    }

    public function test_filter_ohne_etikett(): void
    {
        $this->actingAsRole('viewer');
        $mit = Item::factory()->create(['etikett_gedruckt_am' => now()]);
        $ohne = Item::factory()->create();
        // Die Box-Factory legt sonst je Box einen Raum an
        $raumMit = Room::factory()->create(['etikett_gedruckt_am' => now()]);
        $raumOhne = Room::factory()->create();
        Box::factory()->create(['room_id' => $raumMit->id, 'etikett_gedruckt_am' => now()]);
        $boxOhne = Box::factory()->create(['room_id' => $raumMit->id]);

        $ids = collect($this->getJson('/api/items?no_label=1&status=alle')->json('data.data'))->pluck('id')->all();
        $this->assertSame([$ohne->id], $ids);
        $this->assertSame(1, $this->getJson('/api/items/filter-counts?status=alle')->json('data.no_label_count'));

        $this->assertSame([$boxOhne->id], collect($this->getJson('/api/boxes?no_label=1')->json('data.data'))->pluck('id')->all());
        $this->assertSame([$raumOhne->id], collect($this->getJson('/api/rooms?no_label=1')->json('data'))->pluck('id')->all());
        $this->assertNotContains($mit->id, $ids);
    }
}
