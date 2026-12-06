<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\InventarServer;
use App\Mcp\Tools\FotoVonUrlHinzufuegen;
use App\Mcp\Tools\GegenstandAnzeigen;
use App\Models\Item;
use App\Models\ItemImage;
use App\Support\Bildabruf\AbrufAntwort;
use App\Support\Bildabruf\HttpUebertragung;
use App\Support\Bildabruf\Namensaufloesung;
use App\Support\Bildabruf\Uebertragung;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * foto-von-url-hinzufuegen: Produktbild von einer URL laden.
 * DNS ist ersetzt, der Download läuft durch HttpUebertragung und wird mit Http::fake() simuliert.
 */
class FotoVonUrlTest extends McpTestCase
{
    /** Host → IPs */
    private array $dns = [];

    /** URL → Http::response(…) oder Closure */
    private array $antworten = [];

    /** @var list<array{url: string, host: string, ip: string}> was HttpUebertragung bekam (IP = festgenagelt) */
    private array $aufrufe = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');

        $test = $this;
        $this->app->instance(Namensaufloesung::class, new class($test) extends Namensaufloesung
        {
            public function __construct(private FotoVonUrlTest $test) {}

            public function aufloesen(string $host): array
            {
                return $this->test->dnsFuer($host);
            }
        });
        $this->app->instance(Uebertragung::class, new class($test) extends HttpUebertragung
        {
            public function __construct(private FotoVonUrlTest $test) {}

            public function abrufen(string $url, string $host, int $port, string $ip, int $maxBytes, float $timeout): AbrufAntwort
            {
                $this->test->merke($url, $host, $ip);

                return parent::abrufen($url, $host, $port, $ip, $maxBytes, $timeout);
            }
        });

        Http::preventStrayRequests();
        Http::fake(function (HttpRequest $request) {
            $antwort = $this->antworten[$request->url()] ?? Http::response('', 404);

            return $antwort instanceof \Closure ? $antwort($request) : $antwort;
        });

        $this->dns['bilder.example.ch'] = ['93.184.216.34'];
    }

    public function dnsFuer(string $host): array
    {
        return $this->dns[$host] ?? [];
    }

    public function merke(string $url, string $host, string $ip): void
    {
        $this->aufrufe[] = compact('url', 'host', 'ip');
    }

    private function weiterleitung(string $von, string $nach, int $status = 302): void
    {
        $this->antworten[$von] = Http::response('', $status, ['Location' => $nach]);
    }

    private static function png(int $b = 400, int $h = 300): string
    {
        $bild = imagecreatetruecolor($b, $h);
        imagefill($bild, 0, 0, imagecolorallocate($bild, 30, 120, 200));
        ob_start();
        imagepng($bild);

        return ob_get_clean();
    }

    private static function jpeg(int $b = 400, int $h = 300): string
    {
        $bild = imagecreatetruecolor($b, $h);
        ob_start();
        imagejpeg($bild, null, 90);

        return ob_get_clean();
    }

    private function bildUnter(string $url, string $inhalt, string $typ = 'image/png'): void
    {
        $this->antworten[$url] = Http::response($inhalt, 200, ['Content-Type' => $typ]);
    }

    private function aufruf(array $argumente, string $rolle = 'editor')
    {
        return InventarServer::actingAs($this->mcpUser($rolle))->tool(FotoVonUrlHinzufuegen::class, $argumente);
    }

    // ─── Rechte und Annotationen ────────────────────────────────────────

    public function test_nur_editor_und_admin_sehen_das_werkzeug(): void
    {
        InventarServer::actingAs($this->mcpUser('viewer'))->tools()->assertNotRegistered(FotoVonUrlHinzufuegen::class);
        InventarServer::actingAs($this->mcpUser('editor'))->tools()->assertRegistered(FotoVonUrlHinzufuegen::class);
        InventarServer::actingAs($this->mcpUser('admin'))->tools()->assertRegistered(FotoVonUrlHinzufuegen::class);

        $annotationen = (new \ReflectionClass(FotoVonUrlHinzufuegen::class))->newInstanceWithoutConstructor()->toArray()['annotations'];
        $this->assertTrue($annotationen['openWorldHint']);
        $this->assertArrayNotHasKey('readOnlyHint', $annotationen);
    }

    public function test_viewer_darf_nicht(): void
    {
        $item = Item::factory()->create();
        $this->bildUnter('https://bilder.example.ch/a.png', self::png());

        $this->aufruf(['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/a.png'], 'viewer')
            ->assertHasErrors();

        $this->assertSame([], $this->aufrufe);
        $this->assertSame(0, ItemImage::count());
    }

    public function test_unbekannter_gegenstand_laedt_nichts(): void
    {
        $this->bildUnter('https://bilder.example.ch/a.png', self::png());

        $this->aufruf(['gegenstand' => 'I99999', 'url' => 'https://bilder.example.ch/a.png'])
            ->assertHasErrors(['nicht gefunden']);

        $this->assertSame([], $this->aufrufe);
    }

    // ─── Erfolg ─────────────────────────────────────────────────────────

    public function test_gueltiges_bild_wird_als_produktbild_gespeichert(): void
    {
        $item = Item::factory()->create(['name' => 'Bohrmaschine']);
        $url = 'https://bilder.example.ch/produkte/bosch-psb-18.png?w=800';
        $this->bildUnter($url, self::png(400, 300));

        $this->aufruf(['gegenstand' => "I{$item->id}", 'url' => $url, 'quelle' => 'Galaxus Produktbild'])
            ->assertOk()
            ->assertSee("zu I{$item->id} Bohrmaschine hinzugefügt, als Produktbild gespeichert")
            ->assertSee('400 × 300 px')
            ->assertSee('Quelle: Galaxus Produktbild');

        $foto = ItemImage::sole();
        $this->assertSame(ItemImage::HERKUNFT_PRODUKTBILD, $foto->herkunft);
        $this->assertSame('Galaxus Produktbild', $foto->quelle);
        $this->assertSame($url, $foto->quelle_url);
        $this->assertSame('image/png', $foto->mime_type);
        $this->assertSame('produktbild-bosch-psb-18.png', $foto->filename);
        $this->assertStringStartsWith('images/', $foto->path);
        $this->assertStringEndsWith('.png', $foto->path);
        Storage::disk('public')->assertExists($foto->path);
        $this->assertSame("\x89PNG", substr(Storage::disk('public')->get($foto->path), 0, 4));

        // Verbindung auf die geprüfte IP festgenagelt
        $this->assertSame([['url' => $url, 'host' => 'bilder.example.ch', 'ip' => '93.184.216.34']], $this->aufrufe);
    }

    public function test_neu_kodiert_ohne_angehaengte_daten_und_verkleinert(): void
    {
        $item = Item::factory()->create();
        $this->bildUnter('https://bilder.example.ch/gross.jpg', self::jpeg(3000, 1500).'<?php echo "boese"; ?>', 'image/jpeg');

        $this->aufruf(['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/gross.jpg'])
            ->assertOk()->assertSee('2048 × 1024 px');

        $inhalt = Storage::disk('public')->get(ItemImage::sole()->path);
        $this->assertStringStartsWith("\xFF\xD8\xFF", $inhalt);
        $this->assertStringNotContainsString('<?php', $inhalt);
    }

    public function test_als_titelbild_kommt_an_erste_stelle(): void
    {
        $item = Item::factory()->create();
        $alt = ItemImage::create([
            'imageable_type' => Item::class, 'imageable_id' => $item->id, 'filename' => 'alt.jpg',
            'path' => 'images/alt.jpg', 'mime_type' => 'image/jpeg', 'size' => 1, 'sort_order' => 0,
        ]);
        $this->bildUnter('https://bilder.example.ch/a.png', self::png());

        $this->aufruf(['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/a.png', 'als_titelbild' => true])
            ->assertOk()->assertSee('Es ist jetzt das Titelbild.');

        $reihenfolge = $item->images()->pluck('id')->all();
        $this->assertNotSame($alt->id, $reihenfolge[0]);
        $this->assertSame([$reihenfolge[0], $alt->id], $reihenfolge);
        $this->assertSame(ItemImage::HERKUNFT_EIGENES, $alt->refresh()->herkunft);
    }

    public function test_ohne_titelbild_wird_hinten_angehaengt(): void
    {
        $item = Item::factory()->create();
        $alt = ItemImage::create([
            'imageable_type' => Item::class, 'imageable_id' => $item->id, 'filename' => 'alt.jpg',
            'path' => 'images/alt.jpg', 'mime_type' => 'image/jpeg', 'size' => 1, 'sort_order' => 0,
        ]);
        $this->bildUnter('https://bilder.example.ch/a.png', self::png());

        $this->aufruf(['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/a.png'])->assertOk();

        $this->assertSame($alt->id, $item->images()->first()->id);
    }

    public function test_erlaubte_weiterleitung_wird_verfolgt_und_geprueft(): void
    {
        $item = Item::factory()->create();
        $this->dns['cdn.example.net'] = ['151.101.1.1'];
        $this->weiterleitung('https://bilder.example.ch/a.png', 'https://cdn.example.net/x/a.png');
        $this->weiterleitung('https://cdn.example.net/x/a.png', 'b.png', 301);
        $this->bildUnter('https://cdn.example.net/x/b.png', self::png());

        $this->aufruf(['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/a.png'])->assertOk();

        $this->assertSame(
            ['93.184.216.34', '151.101.1.1', '151.101.1.1'],
            array_column($this->aufrufe, 'ip'),
        );
    }

    public function test_gegenstand_anzeigen_nennt_produktbilder_und_kauffelder(): void
    {
        $item = Item::factory()->create([
            'article_number' => 'ART-77', 'ean' => '4006381333931', 'dealer' => 'Galaxus',
        ]);
        $this->bildUnter('https://bilder.example.ch/a.png', self::png());
        $this->aufruf(['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/a.png', 'quelle' => 'Galaxus'])->assertOk();
        $foto = ItemImage::sole();

        InventarServer::actingAs($this->mcpUser('viewer'))
            ->tool(GegenstandAnzeigen::class, ['gegenstand' => $item->id])
            ->assertOk()
            ->assertSee('Artikelnummer: ART-77')
            ->assertSee('EAN: 4006381333931')
            ->assertSee('Händler: Galaxus')
            ->assertSee("Produktbilder: {$foto->id}");
    }

    // ─── Abgelehnt ──────────────────────────────────────────────────────

    public function test_falscher_typ_wird_abgelehnt(): void
    {
        $item = Item::factory()->create();
        $this->bildUnter('https://bilder.example.ch/seite', '<!doctype html><html>Produktseite</html>', 'text/html; charset=utf-8');

        $this->aufruf(['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/seite'])
            ->assertHasErrors(['kein Bild im Format JPEG, PNG, WebP oder GIF', 'text/html']);

        $this->assertSame(0, ItemImage::count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_content_type_allein_reicht_nicht(): void
    {
        $item = Item::factory()->create();
        $this->bildUnter('https://bilder.example.ch/fake.png', "<?php system('id'); ?>", 'image/png');

        $this->aufruf(['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/fake.png'])
            ->assertHasErrors(['kein Bild']);

        $this->assertSame(0, ItemImage::count());
    }

    public function test_svg_wird_abgelehnt(): void
    {
        $item = Item::factory()->create();
        $this->bildUnter('https://bilder.example.ch/a.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>', 'image/svg+xml');

        $this->aufruf(['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/a.svg'])
            ->assertHasErrors(['kein Bild']);
    }

    public function test_zu_gross_bricht_ab(): void
    {
        $item = Item::factory()->create();
        $this->antworten['https://bilder.example.ch/riesig.jpg'] = Http::response('x', 200, ['Content-Length' => (string) (11 * 1024 * 1024)]);

        $this->aufruf(['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/riesig.jpg'])
            ->assertHasErrors(['grösser als 10 MB']);

        $this->assertSame(0, ItemImage::count());
    }

    public function test_zu_gross_auch_wenn_die_uebertragung_mehr_liefert(): void
    {
        $item = Item::factory()->create();
        $this->bildUnter('https://bilder.example.ch/riesig.jpg', self::jpeg().str_repeat("\0", 10 * 1024 * 1024));

        $this->aufruf(['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/riesig.jpg'])
            ->assertHasErrors(['grösser als 10 MB']);
    }

    public function test_zeitueberschreitung_gibt_deutsche_meldung(): void
    {
        $item = Item::factory()->create();
        $this->antworten['https://bilder.example.ch/langsam.jpg'] = Http::failedConnection('cURL error 28: Operation timed out after 10001 milliseconds');

        $this->aufruf(['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/langsam.jpg'])
            ->assertHasErrors(['Zeitüberschreitung']);
    }

    public function test_http_statt_https(): void
    {
        $item = Item::factory()->create();

        $this->aufruf(['gegenstand' => $item->id, 'url' => 'http://bilder.example.ch/a.png'])
            ->assertHasErrors(['Nur https-Adressen sind erlaubt.']);

        $this->assertSame([], $this->aufrufe);
    }

    #[DataProvider('andereUngueltigeAdressen')]
    public function test_andere_ungueltige_adressen(string $url, string $meldung): void
    {
        $item = Item::factory()->create();

        $this->aufruf(['gegenstand' => $item->id, 'url' => $url])->assertHasErrors([$meldung]);

        $this->assertSame([], $this->aufrufe);
    }

    public static function andereUngueltigeAdressen(): array
    {
        return [
            'file' => ['file:///etc/passwd', 'Nur https'],
            'ftp' => ['ftp://bilder.example.ch/a.png', 'Nur https'],
            'ohne schema' => ['bilder.example.ch/a.png', 'ungültig'],
            'zugangsdaten' => ['https://user:pw@bilder.example.ch/a.png', 'Benutzername oder Passwort'],
            'anderer port' => ['https://bilder.example.ch:8443/a.png', 'Port 443'],
            'unbekannter host' => ['https://gibtsnicht.example.ch/a.png', 'nicht gefunden'],
        ];
    }

    public static function privateZiele(): array
    {
        return [
            'loopback' => ['127.0.0.1'],
            'heimnetz' => ['192.168.10.7'],
            '10er-netz' => ['10.0.0.5'],
            'ipv6 loopback' => ['::1'],
            'link-local' => ['169.254.169.254'],
            'ipv6 ula' => ['fd00::1'],
        ];
    }

    #[DataProvider('privateZiele')]
    public function test_host_mit_privater_ip_wird_abgelehnt(string $ip): void
    {
        $item = Item::factory()->create();
        $this->dns['intern.example.ch'] = [$ip];

        $this->aufruf(['gegenstand' => $item->id, 'url' => 'https://intern.example.ch/a.png'])
            ->assertHasErrors(['internes oder reserviertes Netz']);

        $this->assertSame([], $this->aufrufe, 'keine Verbindung aufgebaut');
    }

    #[DataProvider('privateZiele')]
    public function test_private_ip_direkt_in_der_adresse_wird_abgelehnt(string $ip): void
    {
        $item = Item::factory()->create();
        $host = str_contains($ip, ':') ? "[{$ip}]" : $ip;

        $this->aufruf(['gegenstand' => $item->id, 'url' => "https://{$host}/a.png"])
            ->assertHasErrors(['internes oder reserviertes Netz']);

        $this->assertSame([], $this->aufrufe);
    }

    public function test_host_mit_gemischten_ips_wird_abgelehnt(): void
    {
        $item = Item::factory()->create();
        $this->dns['gemischt.example.ch'] = ['93.184.216.34', '192.168.1.1'];

        $this->aufruf(['gegenstand' => $item->id, 'url' => 'https://gemischt.example.ch/a.png'])
            ->assertHasErrors(['internes oder reserviertes Netz']);

        $this->assertSame([], $this->aufrufe);
    }

    public function test_weiterleitung_auf_private_ip_wird_abgelehnt(): void
    {
        $item = Item::factory()->create();
        $this->dns['router.example.ch'] = ['192.168.1.1'];
        $this->weiterleitung('https://bilder.example.ch/a.png', 'https://router.example.ch/admin.png');

        $this->aufruf(['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/a.png'])
            ->assertHasErrors(['internes oder reserviertes Netz']);

        $this->assertCount(1, $this->aufrufe, 'das Ziel der Weiterleitung wird nicht abgerufen');
    }

    public function test_weiterleitung_auf_ip_literal_und_http_wird_abgelehnt(): void
    {
        $item = Item::factory()->create();
        $this->weiterleitung('https://bilder.example.ch/a.png', 'https://127.0.0.1/a.png');
        $this->weiterleitung('https://bilder.example.ch/b.png', 'http://bilder.example.ch/b.png');

        $this->aufruf(['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/a.png'])
            ->assertHasErrors(['internes oder reserviertes Netz']);
        $this->aufruf(['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/b.png'])
            ->assertHasErrors(['Nur https']);

        $this->assertCount(2, $this->aufrufe);
    }

    public function test_hoechstens_drei_weiterleitungen(): void
    {
        $item = Item::factory()->create();
        foreach (range(0, 3) as $i) {
            $this->weiterleitung("https://bilder.example.ch/{$i}", '/'.($i + 1));
        }
        $this->bildUnter('https://bilder.example.ch/4', self::png());

        $this->aufruf(['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/0'])
            ->assertHasErrors(['Zu viele Weiterleitungen']);

        $this->assertCount(4, $this->aufrufe);
        $this->assertSame(0, ItemImage::count());
    }

    public function test_server_fehler_wird_verstaendlich_gemeldet(): void
    {
        $item = Item::factory()->create();

        $this->aufruf(['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/fehlt.png'])
            ->assertHasErrors(['kein Bild (Status 404)']);
    }

    public function test_rate_limit_pro_minute(): void
    {
        $this->freezeTime();
        $item = Item::factory()->create();
        $editor = $this->mcpUser('editor');
        $this->bildUnter('https://bilder.example.ch/a.png', self::png(20, 20));

        foreach (range(1, FotoVonUrlHinzufuegen::PRO_MINUTE) as $i) {
            InventarServer::actingAs($editor)
                ->tool(FotoVonUrlHinzufuegen::class, ['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/a.png'])
                ->assertOk();
        }

        InventarServer::actingAs($editor)
            ->tool(FotoVonUrlHinzufuegen::class, ['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/a.png'])
            ->assertHasErrors(['Kontingent erschöpft: 10 von 10', 'In 60 Sekunden werden 10 Plätze frei']);

        $this->assertSame(FotoVonUrlHinzufuegen::PRO_MINUTE, ItemImage::count());
    }

    public function test_restkontingent_steht_in_jeder_erfolgsmeldung(): void
    {
        $item = Item::factory()->create();
        $editor = $this->mcpUser('editor');
        $this->bildUnter('https://bilder.example.ch/a.png', self::png(20, 20));

        foreach ([9, 8, 7] as $rest) {
            InventarServer::actingAs($editor)
                ->tool(FotoVonUrlHinzufuegen::class, ['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/a.png'])
                ->assertOk()
                ->assertSee("Kontingent: noch {$rest} von 10 in dieser Minute.");
        }
    }

    public function test_fehlgeschlagene_und_abgelehnte_versuche_zaehlen_nicht(): void
    {
        $item = Item::factory()->create();
        $editor = $this->mcpUser('editor');
        $this->bildUnter('https://bilder.example.ch/a.png', self::png(20, 20));
        $this->bildUnter('https://bilder.example.ch/kaputt', 'kein bild', 'text/html');

        foreach (range(1, 15) as $i) {
            InventarServer::actingAs($editor)
                ->tool(FotoVonUrlHinzufuegen::class, ['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/kaputt'])
                ->assertHasErrors(['kein Bild', 'Kontingent: noch 10 von 10']);
        }

        foreach (range(1, 10) as $i) {
            InventarServer::actingAs($editor)
                ->tool(FotoVonUrlHinzufuegen::class, ['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/a.png'])
                ->assertOk();
        }
        foreach (range(1, 3) as $i) {
            InventarServer::actingAs($editor)
                ->tool(FotoVonUrlHinzufuegen::class, ['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/a.png'])
                ->assertHasErrors(['Kontingent erschöpft']);
        }

        // Gleitendes Fenster: nach Ablauf der ältesten Uploads werden genau diese Plätze frei
        $this->travel(61)->seconds();
        InventarServer::actingAs($editor)
            ->tool(FotoVonUrlHinzufuegen::class, ['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/a.png'])
            ->assertOk()
            ->assertSee('Kontingent: noch 9 von 10');
    }

    public function test_gleitendes_fenster_nennt_naechsten_freien_platz(): void
    {
        $item = Item::factory()->create();
        $editor = $this->mcpUser('editor');
        $this->bildUnter('https://bilder.example.ch/a.png', self::png(20, 20));
        $hochladen = fn () => InventarServer::actingAs($editor)
            ->tool(FotoVonUrlHinzufuegen::class, ['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/a.png']);

        $this->freezeTime();
        foreach (range(1, 3) as $i) {
            $hochladen()->assertOk();
        }
        $this->travel(20)->seconds();
        foreach (range(1, 7) as $i) {
            $hochladen()->assertOk();
        }
        $this->travel(10)->seconds();

        $hochladen()->assertHasErrors(['In 30 Sekunden werden 3 Plätze frei, in 50 Sekunden alle 10.']);

        $this->travel(31)->seconds();
        $hochladen()->assertOk()->assertSee('Kontingent: noch 2 von 10');
    }

    public function test_kontingent_gilt_pro_benutzer(): void
    {
        $item = Item::factory()->create();
        $this->bildUnter('https://bilder.example.ch/a.png', self::png(20, 20));
        $peter = $this->mcpUser('editor');

        foreach (range(1, 10) as $i) {
            InventarServer::actingAs($peter)
                ->tool(FotoVonUrlHinzufuegen::class, ['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/a.png'])
                ->assertOk();
        }

        $this->aufruf(['gegenstand' => $item->id, 'url' => 'https://bilder.example.ch/a.png'])
            ->assertOk()->assertSee('Kontingent: noch 9 von 10');
    }

    public function test_fehlende_url(): void
    {
        $item = Item::factory()->create();

        $this->aufruf(['gegenstand' => $item->id])->assertHasErrors(['url fehlt']);
    }

    // ─── Ein Bild für mehrere Gegenstände ───────────────────────────────

    public function test_ein_download_eine_datei_fuer_mehrere_gegenstaende(): void
    {
        $shellys = Item::factory()->count(3)->sequence(fn ($s) => ['name' => 'Shelly Plus 1PM Mini '.($s->index + 1)])->create();
        $this->bildUnter('https://bilder.example.ch/shelly.png', self::png(400, 300));

        $this->aufruf([
            'gegenstaende' => $shellys->map(fn (Item $i) => "I{$i->id}")->all(),
            'url' => 'https://bilder.example.ch/shelly.png',
            'quelle' => 'Galaxus Produktbild',
        ])
            ->assertOk()
            ->assertSee('Produktbild einmal geladen und 3 Gegenständen zugeordnet')
            ->assertSee('eine gemeinsame Datei, 400 × 300 px')
            ->assertSee("- I{$shellys[0]->id} Shelly Plus 1PM Mini 1: Foto")
            ->assertSee('Kontingent: noch 9 von 10 in dieser Minute.');

        Http::assertSentCount(1);
        $this->assertCount(1, $this->aufrufe);

        $fotos = ItemImage::orderBy('id')->get();
        $this->assertCount(3, $fotos);
        $this->assertSame($shellys->pluck('id')->all(), $fotos->pluck('imageable_id')->all());
        $this->assertCount(1, $fotos->pluck('path')->unique(), 'alle Fotos zeigen auf dieselbe Datei');
        $this->assertCount(1, Storage::disk('public')->allFiles());
        foreach ($fotos as $foto) {
            $this->assertSame(ItemImage::HERKUNFT_PRODUKTBILD, $foto->herkunft);
            $this->assertSame('Galaxus Produktbild', $foto->quelle);
            $this->assertSame('https://bilder.example.ch/shelly.png', $foto->quelle_url);
        }
    }

    public function test_mehrere_zaehlen_als_ein_upload(): void
    {
        $this->freezeTime();
        $items = collect(range(1, 12))->map(function (int $i) {
            fake()->unique(true); // ItemFactory hat nur 8 eindeutige Namen

            return Item::factory()->create(['name' => "Shelly {$i}"]);
        });
        $editor = $this->mcpUser('editor');
        $this->bildUnter('https://bilder.example.ch/a.png', self::png(20, 20));

        InventarServer::actingAs($editor)->tool(FotoVonUrlHinzufuegen::class, [
            'gegenstaende' => $items->pluck('id')->all(), 'url' => 'https://bilder.example.ch/a.png',
        ])->assertOk()->assertSee('12 Gegenständen zugeordnet')->assertSee('Kontingent: noch 9 von 10');

        $this->assertSame(12, ItemImage::count());
    }

    public function test_unbekannte_und_doppelte_werden_uebersprungen(): void
    {
        [$a, $b] = Item::factory()->count(2)->create();
        $this->bildUnter('https://bilder.example.ch/a.png', self::png());

        $this->aufruf([
            'gegenstaende' => ["I{$a->id}", 'I99999', (string) $a->id, $b->id],
            'url' => 'https://bilder.example.ch/a.png',
        ])
            ->assertOk()
            ->assertSee('2 Gegenständen zugeordnet')
            ->assertSee('2 übersprungen.')
            ->assertSee('- I99999: übersprungen (Gegenstand «I99999» nicht gefunden)')
            ->assertSee("übersprungen (doppelt angegeben (I{$a->id}))");

        $this->assertSame([$a->id, $b->id], ItemImage::orderBy('id')->pluck('imageable_id')->all());
        Http::assertSentCount(1);
    }

    public function test_nur_unbekannte_gegenstaende_laedt_nichts(): void
    {
        $this->aufruf(['gegenstaende' => ['I99998', 'I99999'], 'url' => 'https://bilder.example.ch/a.png'])
            ->assertHasErrors(['Keiner der Gegenstände', 'I99998: übersprungen', 'Nichts geladen', 'Kontingent: noch 10 von 10']);

        Http::assertNothingSent();
        $this->assertSame(0, ItemImage::count());
    }

    public function test_fehler_beim_laden_gilt_fuer_alle_und_zaehlt_nicht(): void
    {
        $items = Item::factory()->count(3)->create();
        $this->bildUnter('https://bilder.example.ch/seite', '<html></html>', 'text/html');

        $this->aufruf(['gegenstaende' => $items->pluck('id')->all(), 'url' => 'https://bilder.example.ch/seite'])
            ->assertHasErrors(['kein Bild', 'Kontingent: noch 10 von 10']);

        $this->assertSame(0, ItemImage::count());
    }

    public function test_titelbild_fuer_alle(): void
    {
        $items = Item::factory()->count(2)->create();
        foreach ($items as $item) {
            ItemImage::create([
                'imageable_type' => Item::class, 'imageable_id' => $item->id, 'filename' => 'alt.jpg',
                'path' => "images/alt-{$item->id}.jpg", 'mime_type' => 'image/jpeg', 'size' => 1, 'sort_order' => 0,
            ]);
        }
        $this->bildUnter('https://bilder.example.ch/a.png', self::png());

        $this->aufruf(['gegenstaende' => $items->pluck('id')->all(), 'url' => 'https://bilder.example.ch/a.png', 'als_titelbild' => true])
            ->assertOk()->assertSee('Jeweils als Titelbild.');

        foreach ($items as $item) {
            $this->assertSame(ItemImage::HERKUNFT_PRODUKTBILD, $item->images()->first()->herkunft);
        }
    }

    public function test_gegenstand_und_gegenstaende_gleichzeitig_ist_ein_fehler(): void
    {
        $item = Item::factory()->create();

        $this->aufruf(['gegenstand' => $item->id, 'gegenstaende' => [$item->id], 'url' => 'https://bilder.example.ch/a.png'])
            ->assertHasErrors(['Entweder gegenstand (ein Gegenstand) oder gegenstaende (mehrere gleiche Gegenstände) angeben, nicht beides.']);

        $this->aufruf(['url' => 'https://bilder.example.ch/a.png'])
            ->assertHasErrors(['Gegenstand fehlt']);

        Http::assertNothingSent();
    }

    public function test_hoechstens_50_gegenstaende(): void
    {
        $this->aufruf(['gegenstaende' => range(1, 51), 'url' => 'https://bilder.example.ch/a.png'])
            ->assertHasErrors(['Höchstens 50 Gegenstände pro Aufruf.']);

        Http::assertNothingSent();
    }

    public function test_viewer_darf_auch_mehrere_nicht(): void
    {
        $item = Item::factory()->create();

        $this->aufruf(['gegenstaende' => [$item->id], 'url' => 'https://bilder.example.ch/a.png'], 'viewer')
            ->assertHasErrors();

        Http::assertNothingSent();
    }

    public function test_gemeinsame_datei_bleibt_bis_zum_letzten_foto(): void
    {
        [$a, $b] = Item::factory()->count(2)->create();
        $this->bildUnter('https://bilder.example.ch/a.png', self::png());
        $this->aufruf(['gegenstaende' => [$a->id, $b->id], 'url' => 'https://bilder.example.ch/a.png'])->assertOk();

        [$fotoA, $fotoB] = ItemImage::orderBy('id')->get();
        $pfad = $fotoA->path;

        $fotoA->delete();
        Storage::disk('public')->assertExists($pfad);
        $this->assertSame(1, $b->images()->count());

        $fotoB->delete();
        Storage::disk('public')->assertMissing($pfad);
    }

    public function test_gegenstand_loeschen_entfernt_geteilte_datei_nicht(): void
    {
        [$a, $b] = Item::factory()->count(2)->create();
        $this->bildUnter('https://bilder.example.ch/a.png', self::png());
        $this->aufruf(['gegenstaende' => [$a->id, $b->id], 'url' => 'https://bilder.example.ch/a.png'])->assertOk();
        $pfad = ItemImage::first()->path;

        $a->delete();

        Storage::disk('public')->assertExists($pfad);
        $this->assertSame(1, ItemImage::count());
    }
}
