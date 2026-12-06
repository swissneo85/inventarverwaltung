<?php

namespace App\Actions\Images;

use App\Actions\ActionException;
use App\Models\Item;
use App\Models\ItemImage;
use App\Support\Bildabruf\BildVonUrl;
use App\Support\Bildabruf\SauberesBild;
use Illuminate\Support\Facades\DB;

/**
 * Produktbild von einer URL: sicher herunterladen (BildVonUrl), per Magic Bytes
 * prüfen und neu kodieren (SauberesBild), dann wie ein hochgeladenes Foto
 * speichern (StoreImage) – gekennzeichnet als herkunft = produktbild.
 */
class StoreImageFromUrl
{
    public function __construct(
        private BildVonUrl $abruf,
        private SauberesBild $bereinigung,
        private StoreImage $speichern,
    ) {}

    /**
     * @return array{foto: ItemImage, breite: int, hoehe: int}
     *
     * @throws ActionException mit verständlicher deutscher Meldung
     */
    public function handle(Item $item, string $url, ?string $quelle = null, bool $alsTitelbild = false): array
    {
        $bild = $this->laden($url);
        $foto = $this->speichern->handleInhalt(
            $item, $bild['inhalt'], $bild['ext'], $bild['mime'], $bild['dateiname'], $this->zusatz($url, $quelle),
        );

        if ($alsTitelbild) {
            $this->alsErstes($item, $foto);
        }

        return ['foto' => $foto->refresh(), 'breite' => $bild['breite'], 'hoehe' => $bild['hoehe']];
    }

    /**
     * Ein Bild für mehrere Gegenstände: einmal laden und prüfen, die Datei einmal
     * speichern, für jeden Gegenstand ein eigenes Foto (eigene Reihenfolge/Titelbild),
     * das auf dieselbe Datei zeigt.
     *
     * @param  iterable<Item>  $items
     * @return array{breite: int, hoehe: int, groesse: int, mime: string, fotos: array<int, ItemImage|string>}
     *         fotos: Item-ID → Foto oder Grund, warum es nicht gespeichert wurde
     *
     * @throws ActionException wenn das Bild nicht geladen oder geprüft werden kann
     */
    public function handleMehrere(iterable $items, string $url, ?string $quelle = null, bool $alsTitelbild = false): array
    {
        $bild = $this->laden($url);
        $zusatz = $this->zusatz($url, $quelle);

        $vorlage = null;
        $fotos = [];
        foreach ($items as $item) {
            try {
                $foto = $vorlage === null
                    ? $this->speichern->handleInhalt($item, $bild['inhalt'], $bild['ext'], $bild['mime'], $bild['dateiname'], $zusatz)
                    : $this->speichern->verweisen($item, $vorlage, $zusatz);
                $vorlage ??= $foto;

                if ($alsTitelbild) {
                    $this->alsErstes($item, $foto);
                }
                $fotos[$item->id] = $foto->refresh();
            } catch (\Throwable $e) {
                report($e);
                $fotos[$item->id] = 'Speichern fehlgeschlagen';
            }
        }

        return [
            'breite' => $bild['breite'], 'hoehe' => $bild['hoehe'], 'groesse' => strlen($bild['inhalt']),
            'mime' => $bild['mime'], 'fotos' => $fotos,
        ];
    }

    /** Herunterladen, prüfen, neu kodieren. */
    private function laden(string $url): array
    {
        $geladen = $this->abruf->laden($url);
        $bild = $this->bereinigung->bereinigen($geladen['inhalt'], $geladen['content_type']);

        return $bild + ['dateiname' => $this->dateiname($geladen['url'], $bild['ext'])];
    }

    private function zusatz(string $url, ?string $quelle): array
    {
        return [
            'herkunft' => ItemImage::HERKUNFT_PRODUKTBILD,
            'quelle' => $quelle !== null && trim($quelle) !== '' ? mb_substr(trim($quelle), 0, 200) : null,
            'quelle_url' => $url,
        ];
    }

    /** Neues Foto an die erste Stelle (Titelbild), die anderen rücken nach. */
    private function alsErstes(Item $item, ItemImage $foto): void
    {
        DB::transaction(function () use ($item, $foto) {
            $ids = $item->images()->pluck('id')->reject(fn ($id) => $id === $foto->id)->prepend($foto->id)->values();
            foreach ($ids as $reihenfolge => $id) {
                ItemImage::whereKey($id)->update(['sort_order' => $reihenfolge]);
            }
        });
    }

    /** «produktbild-bosch-psb-18.jpg» aus dem letzten Pfadteil der Adresse */
    private function dateiname(string $url, string $ext): string
    {
        $basis = pathinfo(rawurldecode((string) parse_url($url, PHP_URL_PATH)), PATHINFO_FILENAME);
        $basis = trim((string) preg_replace('/[^A-Za-z0-9_\-]+/', '-', $basis), '-');

        return 'produktbild'.($basis !== '' ? '-'.mb_substr($basis, 0, 80) : '').'.'.$ext;
    }
}
