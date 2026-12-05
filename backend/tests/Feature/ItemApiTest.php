<?php

namespace Tests\Feature;

use App\Models\Box;
use App\Models\Category;
use App\Models\Item;
use App\Models\Room;
use Tests\TestCase;

class ItemApiTest extends TestCase
{
    // --- Anlegen und Standort ------------------------------------------------

    public function test_gegenstand_ohne_ort_landet_in_der_inbox(): void
    {
        $this->actingAsRole('editor');

        $response = $this->postJson('/api/items', ['name' => 'Bohrmaschine'])->assertCreated();

        $item = Item::find($response->json('data.id'));
        $this->assertTrue($item->is_in_inbox);
        $this->assertSame('aktiv', $item->status);
    }

    public function test_gegenstand_ohne_namen_ist_ungueltig(): void
    {
        $this->actingAsRole('editor');

        $this->postJson('/api/items', [])->assertUnprocessable()->assertJsonValidationErrors('name');
    }

    public function test_ungueltiger_status_wird_abgelehnt(): void
    {
        $this->actingAsRole('editor');

        $this->postJson('/api/items', ['name' => 'X', 'status' => 'gestohlen'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');
    }

    public function test_standort_ist_exklusiv_raum_hat_vorrang_vor_box(): void
    {
        $this->actingAsRole('editor');
        $room = Room::factory()->create();
        $box = Box::factory()->create();

        $response = $this->postJson('/api/items', [
            'name' => 'Leiter', 'room_id' => $room->id, 'box_id' => $box->id, 'is_in_inbox' => true,
        ])->assertCreated();

        $item = Item::find($response->json('data.id'));
        $this->assertSame($room->id, $item->room_id);
        $this->assertNull($item->box_id);
        $this->assertFalse($item->is_in_inbox);
    }

    public function test_zubehoer_hat_keinen_eigenen_raum_und_keine_box(): void
    {
        $this->actingAsRole('editor');
        $parent = Item::factory()->inRoom()->create();
        $room = Room::factory()->create();

        $response = $this->postJson('/api/items', [
            'name' => 'Akku', 'parent_item_id' => $parent->id, 'room_id' => $room->id,
        ])->assertCreated();

        $item = Item::find($response->json('data.id'));
        $this->assertSame($parent->id, $item->parent_item_id);
        $this->assertNull($item->room_id);
        $this->assertNull($item->box_id);
    }

    public function test_viewer_darf_keinen_gegenstand_anlegen(): void
    {
        $this->actingAsRole('viewer');

        $this->postJson('/api/items', ['name' => 'X'])->assertForbidden();
        $this->assertDatabaseCount('items', 0);
    }

    // --- Bearbeiten und Verschieben -----------------------------------------

    public function test_bearbeiten_aendert_nur_gesendete_felder(): void
    {
        $this->actingAsRole('editor');
        $room = Room::factory()->create();
        $item = Item::factory()->inRoom($room)->create(['name' => 'Alt', 'brand' => 'Bosch']);

        $this->putJson("/api/items/{$item->id}", ['name' => 'Neu'])->assertOk();

        $item->refresh();
        $this->assertSame('Neu', $item->name);
        $this->assertSame('Bosch', $item->brand);
        $this->assertSame($room->id, $item->room_id);
    }

    public function test_bearbeiten_mit_box_entfernt_den_raum(): void
    {
        $this->actingAsRole('editor');
        $item = Item::factory()->inRoom()->create();
        $box = Box::factory()->create();

        $this->putJson("/api/items/{$item->id}", ['box_id' => $box->id])->assertOk();

        $item->refresh();
        $this->assertSame($box->id, $item->box_id);
        $this->assertNull($item->room_id);
    }

    public function test_bearbeiten_mit_leerem_ort_legt_in_die_inbox(): void
    {
        $this->actingAsRole('editor');
        $item = Item::factory()->inRoom()->create();

        $this->putJson("/api/items/{$item->id}", ['room_id' => null])->assertOk();

        $item->refresh();
        $this->assertNull($item->room_id);
        $this->assertTrue($item->is_in_inbox);
    }

    public function test_in_box_legen(): void
    {
        $this->actingAsRole('editor');
        $item = Item::factory()->inRoom()->create();
        $box = Box::factory()->create();

        $this->postJson("/api/items/{$item->id}/assign-box", ['box_id' => $box->id])->assertOk();

        $item->refresh();
        $this->assertSame($box->id, $item->box_id);
        $this->assertNull($item->room_id);
        $this->assertFalse($item->is_in_inbox);
    }

    public function test_in_raum_legen(): void
    {
        $this->actingAsRole('editor');
        $item = Item::factory()->inBox()->create();
        $room = Room::factory()->create();

        $this->postJson("/api/items/{$item->id}/assign-room", ['room_id' => $room->id])->assertOk();

        $item->refresh();
        $this->assertSame($room->id, $item->room_id);
        $this->assertNull($item->box_id);
    }

    public function test_in_die_inbox_verschieben(): void
    {
        $this->actingAsRole('editor');
        $item = Item::factory()->inBox()->create();

        $this->postJson("/api/items/{$item->id}/move-to-inbox")->assertOk();

        $item->refresh();
        $this->assertNull($item->box_id);
        $this->assertTrue($item->is_in_inbox);
    }

    public function test_viewer_darf_nicht_verschieben(): void
    {
        $this->actingAsRole('viewer');
        $item = Item::factory()->inRoom()->create();
        $box = Box::factory()->create();

        $this->postJson("/api/items/{$item->id}/assign-box", ['box_id' => $box->id])->assertForbidden();
        $this->assertNull($item->fresh()->box_id);
    }

    public function test_gegenstand_kann_nicht_sein_eigenes_zubehoer_sein(): void
    {
        $this->actingAsRole('editor');
        $item = Item::factory()->create();

        $this->postJson("/api/items/{$item->id}/assign-item", ['parent_item_id' => $item->id])
            ->assertUnprocessable();
    }

    public function test_zirkelbezug_beim_zubehoer_wird_verhindert(): void
    {
        $this->actingAsRole('editor');
        $bohrer = Item::factory()->inRoom()->create();
        $koffer = Item::factory()->accessoryOf($bohrer)->create();

        // Bohrer in seinen eigenen Koffer legen, der schon Zubehör des Bohrers ist
        $this->postJson("/api/items/{$bohrer->id}/assign-item", ['parent_item_id' => $koffer->id])
            ->assertUnprocessable();
        $this->putJson("/api/items/{$bohrer->id}", ['parent_item_id' => $koffer->id])
            ->assertUnprocessable();

        $this->assertNull($bohrer->fresh()->parent_item_id);
    }

    // --- Löschen ------------------------------------------------------------

    public function test_admin_loescht_gegenstand(): void
    {
        $this->actingAsRole('admin');
        $item = Item::factory()->create();

        $this->deleteJson("/api/items/{$item->id}")->assertOk();

        $this->assertModelMissing($item);
    }

    public function test_editor_darf_nicht_loeschen(): void
    {
        $this->actingAsRole('editor');
        $item = Item::factory()->create();

        $this->deleteJson("/api/items/{$item->id}")->assertForbidden();
        $this->assertModelExists($item);
    }

    public function test_gegenstand_mit_zubehoer_wird_heute_nicht_geloescht(): void
    {
        // Heutiges Verhalten. Laut MCP-Plan soll Zubehör künftig an den Ort des
        // Gegenstands verschoben werden; dann wird dieser Test angepasst.
        $this->actingAsRole('admin');
        $item = Item::factory()->inRoom()->create();
        Item::factory()->accessoryOf($item)->create();

        $this->deleteJson("/api/items/{$item->id}")->assertUnprocessable();
        $this->assertModelExists($item);
    }

    // --- Liste, Filter, Suche -----------------------------------------------

    public function test_liste_zeigt_standardmaessig_nur_aktive(): void
    {
        $this->actingAsRole('viewer');
        Item::factory()->create(['name' => 'Aktiv']);
        Item::factory()->withStatus('verkauft')->create(['name' => 'Verkauft']);

        $this->getJson('/api/items')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.name', 'Aktiv');

        $this->getJson('/api/items?status=alle')->assertJsonPath('data.total', 2);
        $this->getJson('/api/items?status[]=verkauft')->assertJsonPath('data.data.0.name', 'Verkauft');
    }

    public function test_unbekannter_status_filter_gibt_422(): void
    {
        $this->actingAsRole('viewer');

        $this->getJson('/api/items?status=gestohlen')->assertUnprocessable();
    }

    public function test_zubehoer_ist_in_der_liste_standardmaessig_ausgeblendet(): void
    {
        $this->actingAsRole('viewer');
        $parent = Item::factory()->inRoom()->create(['name' => 'Bohrmaschine']);
        Item::factory()->accessoryOf($parent)->create(['name' => 'Akku']);

        $this->getJson('/api/items')->assertJsonPath('data.total', 1);
        $this->getJson('/api/items?show_accessories=1')->assertJsonPath('data.total', 2);
    }

    public function test_filter_nach_raum_und_box(): void
    {
        $this->actingAsRole('viewer');
        $room = Room::factory()->create();
        $box = Box::factory()->create(['room_id' => $room->id]);
        Item::factory()->inRoom($room)->create(['name' => 'Lose im Raum']);
        Item::factory()->inBox($box)->create(['name' => 'In der Box']);
        Item::factory()->inRoom()->create(['name' => 'Anderer Raum']);

        $this->getJson("/api/items?box_id={$box->id}")
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.name', 'In der Box');

        // Heute findet der Raumfilter nur lose Gegenstände, nicht die in Boxen des Raums.
        $this->getJson("/api/items?room_id={$room->id}")
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.name', 'Lose im Raum');
    }

    public function test_suche_nach_text_und_display_id(): void
    {
        $this->actingAsRole('viewer');
        $bohrer = Item::factory()->create(['name' => 'Bohrmaschine', 'brand' => 'Bosch']);
        Item::factory()->create(['name' => 'Zelt', 'brand' => 'Vaude']);

        $this->getJson('/api/items?search=bosch')
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $bohrer->id);

        $this->getJson("/api/items?search=I{$bohrer->id}")
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.id', $bohrer->id);
    }

    public function test_anzeigen_per_display_id(): void
    {
        $this->actingAsRole('viewer');
        $item = Item::factory()->create();

        $this->getJson("/api/items/I{$item->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $item->id)
            ->assertJsonPath('data.display_id', "I{$item->id}");
    }

    // --- Kaufpreis ----------------------------------------------------------

    public function test_kaufpreis_nur_mit_berechtigung_sichtbar(): void
    {
        $item = Item::factory()->create(['purchase_price' => 199.90]);

        $this->actingAsRole('editor');
        $this->getJson("/api/items/{$item->id}")->assertOk()->assertJsonMissingPath('data.purchase_price');
        $this->getJson('/api/items')->assertJsonMissingPath('data.data.0.purchase_price');

        $this->actingAsRole('editor', ['kaufpreis_sichtbar' => true]);
        $this->getJson("/api/items/{$item->id}")->assertJsonPath('data.purchase_price', '199.90');

        $this->actingAsRole('admin');
        $this->getJson('/api/items')->assertJsonPath('data.data.0.purchase_price', '199.90');
    }

    public function test_kaufpreis_ist_auch_in_der_ausleihliste_verborgen(): void
    {
        $person = \Database\Factories\PersonFactory::new()->create();
        Item::factory()->create(['purchase_price' => 50, 'loaned_to_person_id' => $person->id]);

        $this->actingAsRole('viewer');

        $this->getJson('/api/loans')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonMissingPath('data.0.purchase_price');
    }

    // --- Kategorie-Rechte für viewer ----------------------------------------

    public function test_viewer_mit_kategorie_rechten_sieht_nur_erlaubte(): void
    {
        $erlaubt = Category::factory()->create();
        $gesperrt = Category::factory()->create();
        $sichtbar = Item::factory()->create(['category_id' => $erlaubt->id, 'name' => 'A erlaubt']);
        Item::factory()->create(['category_id' => null, 'name' => 'B ohne Kategorie']);
        $versteckt = Item::factory()->create(['category_id' => $gesperrt->id, 'name' => 'C gesperrt']);

        $viewer = $this->actingAsRole('viewer');
        $viewer->categoryPermissions()->attach($erlaubt->id);

        $this->getJson('/api/items')
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.data.0.id', $sichtbar->id);

        $this->getJson("/api/items/{$versteckt->id}")->assertNotFound();
    }

    public function test_viewer_ohne_kategorie_rechte_sieht_alles(): void
    {
        Item::factory()->create(['category_id' => Category::factory()->create()->id]);
        Item::factory()->create();

        $this->actingAsRole('viewer');

        $this->getJson('/api/items')->assertJsonPath('data.total', 2);
    }

    public function test_editor_sieht_alles_trotz_kategorie_rechten(): void
    {
        $erlaubt = Category::factory()->create();
        Item::factory()->create(['category_id' => $erlaubt->id]);
        Item::factory()->create(['category_id' => Category::factory()->create()->id]);

        $editor = $this->actingAsRole('editor');
        $editor->categoryPermissions()->attach($erlaubt->id);

        $this->getJson('/api/items')->assertJsonPath('data.total', 2);
    }
}
