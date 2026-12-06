<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\InventarServer;
use App\Mcp\Tools\FotosAnzeigen;
use App\Models\Category;
use App\Models\Item;
use App\Models\ItemImage;
use App\Support\ResizedImage;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;

/**
 * Schritt 9: Fotos verkleinert an Claude zurückgeben.
 */
class FotosAnzeigenTest extends McpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
    }

    private function foto(Item $item, int $breite, int $hoehe, string $name = 'a'): ItemImage
    {
        $bild = imagecreatetruecolor($breite, $hoehe);
        imagefill($bild, 0, 0, imagecolorallocate($bild, 200, 50, 50));
        ob_start();
        imagejpeg($bild, null, 90);
        Storage::disk('public')->put("images/{$name}.jpg", ob_get_clean());

        return ItemImage::create([
            'imageable_type' => Item::class, 'imageable_id' => $item->id, 'filename' => "{$name}.jpg",
            'path' => "images/{$name}.jpg", 'mime_type' => 'image/jpeg', 'size' => 1,
            'sort_order' => $item->images()->count(),
        ]);
    }

    /** tools/call über HTTP, liefert result.content */
    private function aufruf(array $argumente, string $rolle = 'viewer'): array
    {
        Passport::actingAs($this->mcpUser($rolle), ['mcp:use'], 'api');

        return $this->postJson(self::MCP.'/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'fotos-anzeigen', 'arguments' => $argumente],
        ])->assertOk()->json('result');
    }

    public function test_ist_fuer_alle_rollen_da_und_nur_lesend(): void
    {
        InventarServer::actingAs($this->mcpUser('viewer'))->tools()->assertRegistered(FotosAnzeigen::class);

        $annotationen = (new \ReflectionClass(FotosAnzeigen::class))->newInstanceWithoutConstructor()->toArray()['annotations'];
        $this->assertTrue($annotationen['readOnlyHint']);
    }

    public function test_beschreibung_trifft_fragen_wie_wie_sieht_es_aus(): void
    {
        $beschreibung = (new \ReflectionClass(FotosAnzeigen::class))->newInstanceWithoutConstructor()->description();
        $this->assertStringContainsString('Wie sieht I57 aus?', $beschreibung);
    }

    public function test_liefert_text_und_verkleinerte_jpegs(): void
    {
        $item = Item::factory()->create(['name' => 'Bohrmaschine']);
        $gross = $this->foto($item, 2000, 1000, 'gross');
        $this->foto($item, 300, 200, 'klein');

        $result = $this->aufruf(['gegenstand' => "I{$item->id}"]);

        $this->assertFalse($result['isError'] ?? false);
        $this->assertSame('text', $result['content'][0]['type']);
        $this->assertStringContainsString("I{$item->id} Bohrmaschine: Fotos 1–2 von 2 (IDs {$gross->id}", $result['content'][0]['text']);
        $this->assertCount(3, $result['content']);

        $erstes = getimagesizefromstring(base64_decode($result['content'][1]['data']));
        $this->assertSame('image/jpeg', $result['content'][1]['mimeType']);
        $this->assertSame([1024, 512], [$erstes[0], $erstes[1]]);

        $zweites = getimagesizefromstring(base64_decode($result['content'][2]['data']));
        $this->assertSame([300, 200], [$zweites[0], $zweites[1]], 'kleine Bilder werden nicht vergrössert');
    }

    public function test_groesse_klein_und_zwischenspeicher(): void
    {
        $item = Item::factory()->create();
        $foto = $this->foto($item, 2000, 1500);

        $result = $this->aufruf(['gegenstand' => $item->id, 'groesse' => 'klein']);
        $groesse = getimagesizefromstring(base64_decode($result['content'][1]['data']));
        $this->assertSame([512, 384], [$groesse[0], $groesse[1]]);

        Storage::disk('local')->assertExists("thumbs/{$foto->id}-512.jpg");

        $foto->delete();
        Storage::disk('local')->assertMissing("thumbs/{$foto->id}-512.jpg");
    }

    public function test_max_und_ab_blaettern(): void
    {
        $item = Item::factory()->create();
        $fotos = collect(range(1, 5))->map(fn ($i) => $this->foto($item, 100, 100, "f{$i}"));

        $result = $this->aufruf(['gegenstand' => $item->id, 'max' => 2]);
        $this->assertCount(3, $result['content']);
        $this->assertStringContainsString('Fotos 1–2 von 5', $result['content'][0]['text']);
        $this->assertStringContainsString('Weitere mit ab=3', $result['content'][0]['text']);

        InventarServer::actingAs($this->mcpUser('viewer'))
            ->tool(FotosAnzeigen::class, ['gegenstand' => $item->id, 'ab' => 4])
            ->assertOk()
            ->assertSee("Fotos 4–5 von 5 (IDs {$fotos[3]->id}, {$fotos[4]->id})")
            ->assertDontSee('Weitere');
    }

    public function test_fehlerfaelle(): void
    {
        $ohne = Item::factory()->create(['name' => 'Zelt']);
        $mit = Item::factory()->create();
        $this->foto($mit, 100, 100);

        InventarServer::actingAs($this->mcpUser('viewer'))
            ->tool(FotosAnzeigen::class, ['gegenstand' => $ohne->id])
            ->assertHasErrors(['hat keine Fotos']);

        InventarServer::actingAs($this->mcpUser('viewer'))
            ->tool(FotosAnzeigen::class, ['gegenstand' => $mit->id, 'ab' => 3])
            ->assertHasErrors(['hat nur 1 Fotos']);

        InventarServer::actingAs($this->mcpUser('viewer'))
            ->tool(FotosAnzeigen::class, ['gegenstand' => $mit->id, 'max' => 7])
            ->assertHasErrors(['Höchstens 6 Fotos pro Aufruf.']);
    }

    public function test_fehlende_datei_wird_gemeldet_statt_abzubrechen(): void
    {
        $item = Item::factory()->create();
        $foto = $this->foto($item, 100, 100);
        Storage::disk('public')->delete($foto->path);

        InventarServer::actingAs($this->mcpUser('viewer'))
            ->tool(FotosAnzeigen::class, ['gegenstand' => $item->id])
            ->assertOk()
            ->assertSee("Foto {$foto->id}: Die Datei zu Foto {$foto->id} fehlt");
    }

    public function test_kategorie_rechte_gelten(): void
    {
        $geheim = Category::factory()->create();
        $erlaubt = Category::factory()->create();
        $item = Item::factory()->create(['category_id' => $geheim->id]);
        $this->foto($item, 100, 100);

        $viewer = $this->mcpUser('viewer');
        $viewer->categoryPermissions()->attach($erlaubt->id);

        InventarServer::actingAs($viewer)
            ->tool(FotosAnzeigen::class, ['gegenstand' => $item->id])
            ->assertHasErrors(['nicht gefunden']);
    }

    public function test_bild_unter_der_grenze_bleibt_jpeg_in_originalgroesse(): void
    {
        $item = Item::factory()->create();
        $foto = $this->foto($item, 800, 600);

        $bytes = app(ResizedImage::class)->jpeg($foto, ResizedImage::MITTEL);

        $this->assertStringStartsWith("\xFF\xD8", $bytes);
        $this->assertSame([800, 600], array_slice(getimagesizefromstring($bytes), 0, 2));
    }
}
