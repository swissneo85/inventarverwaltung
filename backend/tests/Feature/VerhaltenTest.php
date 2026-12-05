<?php

namespace Tests\Feature;

use App\Models\Box;
use App\Models\Category;
use App\Models\Item;
use App\Models\Room;
use Database\Factories\PersonFactory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Hält das heutige API-Verhalten fest, bevor die Logik in Actions ausgelagert wird
 * (Schritt 3 im MCP-Plan). Ergänzt ItemApiTest, BoxApiTest und RoomApiTest.
 */
class VerhaltenTest extends TestCase
{
    // --- Gegenstände bearbeiten -------------------------------------------------

    public function test_bearbeiten_mit_oberem_gegenstand_macht_zubehoer(): void
    {
        $this->actingAsRole('editor');
        $koffer = Item::factory()->inRoom()->create();
        $bit = Item::factory()->inRoom()->create();

        $this->putJson("/api/items/{$bit->id}", ['parent_item_id' => $koffer->id])
            ->assertOk()
            ->assertJsonPath('message', 'Item aktualisiert');

        $bit->refresh();
        $this->assertSame($koffer->id, $bit->parent_item_id);
        $this->assertNull($bit->room_id);
        $this->assertFalse($bit->is_in_inbox);
    }

    public function test_bearbeiten_leere_fremdschluessel_werden_null(): void
    {
        $this->actingAsRole('editor');
        $person = PersonFactory::new()->create();
        $item = Item::factory()->inRoom()->create(['person_id' => $person->id]);

        $this->putJson("/api/items/{$item->id}", ['person_id' => ''])->assertOk();

        $this->assertNull($item->fresh()->person_id);
        $this->assertNotNull($item->fresh()->room_id);
    }

    public function test_bearbeiten_sich_selbst_als_oberen_gegenstand_gibt_422(): void
    {
        $this->actingAsRole('editor');
        $item = Item::factory()->create();

        $this->putJson("/api/items/{$item->id}", ['parent_item_id' => $item->id])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Ein Item kann nicht sein eigenes übergeordnetes Item sein.');
    }

    public function test_bearbeiten_unbekannter_gegenstand_gibt_404(): void
    {
        $this->actingAsRole('editor');

        $this->putJson('/api/items/999', ['name' => 'X'])
            ->assertNotFound()
            ->assertJsonPath('message', 'Item nicht gefunden');
    }

    public function test_antwort_beim_anlegen_hat_bisheriges_format(): void
    {
        $this->actingAsRole('admin');
        $room = Room::factory()->create();

        $this->postJson('/api/items', ['name' => 'Zelt', 'room_id' => $room->id, 'purchase_price' => 120])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Item erstellt')
            ->assertJsonPath('data.room.id', $room->id)
            ->assertJsonPath('data.purchase_price', '120.00');
    }

    public function test_in_box_legen_antwort_enthaelt_box(): void
    {
        $this->actingAsRole('editor');
        $item = Item::factory()->create();
        $box = Box::factory()->create();

        $this->postJson("/api/items/{$item->id}/assign-box", ['box_id' => $box->id])
            ->assertOk()
            ->assertJsonPath('message', 'Item zugewiesen')
            ->assertJsonPath('data.box.id', $box->id);
    }

    public function test_zubehoer_zuordnen(): void
    {
        $this->actingAsRole('editor');
        $bohrer = Item::factory()->inRoom()->create();
        $koffer = Item::factory()->inRoom()->create();

        $this->postJson("/api/items/{$koffer->id}/assign-item", ['parent_item_id' => $bohrer->id])
            ->assertOk()
            ->assertJsonPath('data.parent_item.id', $bohrer->id);

        $this->assertNull($koffer->fresh()->room_id);
    }

    public function test_verschieben_unbekannter_gegenstand_gibt_404(): void
    {
        $this->actingAsRole('editor');
        $box = Box::factory()->create();

        $this->postJson('/api/items/999/assign-box', ['box_id' => $box->id])->assertNotFound();
        $this->postJson('/api/items/999/move-to-inbox')->assertNotFound();
    }

    // --- Liste --------------------------------------------------------------

    public function test_filterzaehler(): void
    {
        $this->actingAsRole('viewer');
        $cat = Category::factory()->create();
        Item::factory()->create();                                   // Inbox, ohne Kategorie
        Item::factory()->inRoom()->create(['category_id' => $cat->id, 'warranty_until' => now()->addDays(10)]);

        $this->getJson('/api/items/filter-counts')
            ->assertOk()
            ->assertJsonPath('data.inbox_count', 1)
            ->assertJsonPath('data.no_category_count', 1)
            ->assertJsonPath('data.no_photo_count', 2)
            ->assertJsonPath('data.warranty_expiring_count', 1);
    }

    public function test_suche_nach_box_display_id(): void
    {
        $this->actingAsRole('viewer');
        $box = Box::factory()->create();
        Item::factory()->inBox($box)->create(['name' => 'In der Box']);
        Item::factory()->create(['name' => 'Woanders']);

        $this->getJson('/api/items?search=B' . $box->id)
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.data.0.name', 'In der Box');
    }

    public function test_status_alle_zeigt_auch_archivierte(): void
    {
        $this->actingAsRole('viewer');
        Item::factory()->create();
        Item::factory()->withStatus('verkauft')->create();

        $this->getJson('/api/items?status[]=alle')->assertOk()->assertJsonPath('data.total', 2);
        $this->getJson('/api/items?status[]=verkauft')->assertOk()->assertJsonPath('data.total', 1);
    }

    // --- Boxen und Räume ---------------------------------------------------

    public function test_box_bearbeiten(): void
    {
        $this->actingAsRole('editor');
        $box = Box::factory()->create(['name' => 'Alt']);

        $this->putJson("/api/boxes/{$box->id}", ['name' => 'Neu', 'box_type' => 'Kiste'])
            ->assertOk()
            ->assertJsonPath('message', 'Box aktualisiert')
            ->assertJsonPath('data.name', 'Neu');

        $this->assertSame('Kiste', $box->fresh()->box_type);
    }

    public function test_box_per_display_id_anzeigen(): void
    {
        $this->actingAsRole('viewer');
        $box = Box::factory()->create();
        Item::factory()->inBox($box)->count(2)->create();

        $this->getJson('/api/boxes/B' . $box->id)
            ->assertOk()
            ->assertJsonPath('data.id', $box->id)
            ->assertJsonPath('data.items_count', 2);
    }

    public function test_unbekannte_box_bearbeiten_gibt_404(): void
    {
        $this->actingAsRole('editor');

        $this->putJson('/api/boxes/999', ['name' => 'X'])
            ->assertNotFound()
            ->assertJsonPath('message', 'Box nicht gefunden');
    }

    public function test_volle_box_loeschen_meldet_anzahl(): void
    {
        $this->actingAsRole('admin');
        $box = Box::factory()->create();
        Item::factory()->inBox($box)->count(2)->create();

        $this->deleteJson("/api/boxes/{$box->id}")
            ->assertStatus(400)
            ->assertJsonPath('message', 'Box ist nicht leer – bitte zuerst Inhalt verschieben oder entfernen. (2 Items vorhanden)');
    }

    public function test_raum_mit_inhalt_loeschen_meldet_anzahl(): void
    {
        $this->actingAsRole('admin');
        $room = Room::factory()->create();
        Item::factory()->inRoom($room)->create();
        Box::factory()->create(['room_id' => $room->id, 'is_in_inbox' => false]);

        $this->deleteJson("/api/rooms/{$room->id}")
            ->assertStatus(400)
            ->assertJsonPath('message', 'Raum kann nicht gelöscht werden. Enthält 1 Items und 1 Boxen.');
    }

    // --- QR-Code ----------------------------------------------------------

    public function test_qr_code_scannen_findet_gegenstand_und_box(): void
    {
        $this->actingAsRole('viewer');
        $item = Item::factory()->create(['qr_token' => 'tok-item']);
        $box = Box::factory()->create(['qr_token' => 'tok-box']);

        $this->postJson('/api/scan', ['token' => 'tok-item'])
            ->assertOk()
            ->assertJsonPath('data.type', 'item')
            ->assertJsonPath('data.data.id', $item->id);

        $this->postJson('/api/scan', ['token' => 'tok-box'])
            ->assertOk()
            ->assertJsonPath('data.type', 'box')
            ->assertJsonPath('data.data.id', $box->id);

        $this->postJson('/api/scan', ['token' => 'gibtsnicht'])->assertNotFound();
    }

    // --- Dateien ----------------------------------------------------------

    public function test_foto_hochladen(): void
    {
        Storage::fake('public');
        $this->actingAsRole('editor');
        $item = Item::factory()->create();

        $response = $this->post("/api/items/{$item->id}/images", [
            'image' => UploadedFile::fake()->image('foto.png', 20, 20),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('message', 'Bild hochgeladen');

        $path = $response->json('data.path');
        $this->assertMatchesRegularExpression('#^images/[0-9a-f-]{36}\.png$#', $path);
        Storage::disk('public')->assertExists($path);
        $this->assertSame(0, $item->images()->first()->sort_order);
    }

    public function test_getarntes_php_als_foto_wird_abgelehnt(): void
    {
        Storage::fake('public');
        $this->actingAsRole('editor');
        $item = Item::factory()->create();

        $this->post("/api/items/{$item->id}/images", [
            'image' => $this->echteDatei('foto.jpg', "<?php echo 'x';"),
        ], ['Accept' => 'application/json'])->assertUnprocessable();

        $this->assertSame(0, $item->images()->count());
    }

    public function test_dokument_hochladen(): void
    {
        Storage::fake('public');
        $this->actingAsRole('editor');
        $item = Item::factory()->create();

        $response = $this->post("/api/items/{$item->id}/documents", [
            'file' => $this->echteDatei('rechnung.pdf', "%PDF-1.4\n%%EOF\n"),
            'type' => 'quittung',
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('message', 'Dokument hochgeladen');

        $path = $response->json('data.file_path');
        $this->assertStringStartsWith("documents/items/{$item->id}/", $path);
        $this->assertStringEndsWith('.pdf', $path);
        Storage::disk('public')->assertExists($path);
    }

    // --- Dashboard --------------------------------------------------------

    public function test_dashboard_kategorien_verteilung(): void
    {
        $this->actingAsRole('viewer');
        $werkzeug = Category::factory()->create(['name' => 'Werkzeug']);
        $leer = Category::factory()->create(['name' => 'Leer']);
        Item::factory()->count(2)->create(['category_id' => $werkzeug->id]);

        $this->getJson('/api/dashboard/categories')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Werkzeug')
            ->assertJsonPath('data.0.items_count', 2);
    }

    public function test_dashboard_kennzahlen_und_raeume(): void
    {
        $this->actingAsRole('viewer');
        Item::factory()->create();
        Item::factory()->inRoom()->create();

        $this->getJson('/api/dashboard/stats')
            ->assertOk()
            ->assertJsonPath('data.items.total', 2)
            ->assertJsonPath('data.items.in_inbox', 1);
        $this->getJson('/api/dashboard/rooms')->assertOk()->assertJsonCount(1, 'data');
    }

    // --- Routing ----------------------------------------------------------

    public function test_unbekannter_pfad_gibt_404(): void
    {
        $this->get('/gibt/es/nicht')->assertNotFound();
        $this->getJson('/api/gibt-es-nicht')->assertNotFound();
    }

    public function test_health_check(): void
    {
        $this->getJson('/health')->assertOk()->assertJsonPath('status', 'ok');
    }

    /**
     * Hochgeladene Datei mit echtem Inhalt. Anders als bei UploadedFile::fake() erkennt
     * Laravel den Typ hier aus dem Inhalt (wie in Produktion), nicht aus dem Namen.
     */
    private function echteDatei(string $name, string $inhalt): UploadedFile
    {
        $pfad = tempnam(sys_get_temp_dir(), 'upl');
        file_put_contents($pfad, $inhalt);

        return new UploadedFile($pfad, $name, null, null, true);
    }
}
