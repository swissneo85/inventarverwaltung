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
        $geladen = $this->abruf->laden($url);
        $bild = $this->bereinigung->bereinigen($geladen['inhalt'], $geladen['content_type']);

        $foto = $this->speichern->handleInhalt(
            $item,
            $bild['inhalt'],
            $bild['ext'],
            $bild['mime'],
            $this->dateiname($geladen['url'], $bild['ext']),
            [
                'herkunft' => ItemImage::HERKUNFT_PRODUKTBILD,
                'quelle' => $quelle !== null && trim($quelle) !== '' ? mb_substr(trim($quelle), 0, 200) : null,
                'quelle_url' => $url,
            ],
        );

        if ($alsTitelbild) {
            $this->alsErstes($item, $foto);
        }

        return ['foto' => $foto->refresh(), 'breite' => $bild['breite'], 'hoehe' => $bild['hoehe']];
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
