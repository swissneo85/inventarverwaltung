<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\Darstellung;
use App\Models\Item;
use App\Models\ItemDocument;
use App\Models\ItemImage;
use App\Support\IdResolver;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('gegenstand-anzeigen')]
#[Title('Gegenstand anzeigen')]
#[Description('Zeigt alle Angaben zu einem Gegenstand: Felder, Standort, Zubehör, Ausleihe und die Liste der Fotos und Dokumente (ohne Inhalte).')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class GegenstandAnzeigen extends InventarTool
{
    /** Feldnamen für die Textausgabe */
    private const BESCHRIFTUNG = [
        'beschreibung' => 'Beschreibung', 'marke' => 'Marke', 'modell' => 'Modell',
        'seriennummer' => 'Seriennummer', 'artikelnummer' => 'Artikelnummer', 'ean' => 'EAN',
        'inventarnummer' => 'Inventarnummer', 'kategorie' => 'Kategorie', 'unterkategorie' => 'Unterkategorie',
        'besitzer' => 'Besitzer', 'ausgeliehen_an' => 'Ausgeliehen an', 'menge' => 'Menge', 'einheit' => 'Einheit',
        'zustand' => 'Zustand', 'status' => 'Status', 'status_datum' => 'Status seit', 'status_notiz' => 'Status-Notiz',
        'kaufdatum' => 'Kaufdatum', 'garantie_bis' => 'Garantie bis', 'kaufpreis' => 'Kaufpreis', 'waehrung' => 'Währung',
        'haendler' => 'Händler', 'kaufort' => 'Kaufort', 'bestellnummer' => 'Bestellnummer', 'notizen' => 'Notizen',
        'standort' => 'Standort', 'angelegt' => 'Angelegt', 'geaendert' => 'Geändert',
    ];

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $request->validate(['gegenstand' => 'required']);
        $user = $this->benutzer($request);

        $item = IdResolver::itemOrFail($request->get('gegenstand'), $user);
        $item->load(['category', 'subcategory', 'person', 'loanedToPerson', 'room', 'box.room', 'images', 'documents']);

        $daten = Darstellung::gegenstandVoll($item, $user);

        $zubehoer = $item->childItems()->visibleToUser($user)->with(['category', 'box.room', 'room'])
            ->withCount('images')->orderBy('name')->get();
        $daten['zubehoer'] = $zubehoer->map(fn (Item $z) => Darstellung::gegenstandKurz($z))->all();
        $daten['fotos'] = $item->images->map(fn (ItemImage $b) => array_filter([
            'foto_id' => $b->id, 'datei' => $b->filename, 'herkunft' => $b->herkunft ?? ItemImage::HERKUNFT_EIGENES,
            'quelle' => $b->quelle, 'quelle_url' => $b->quelle_url,
        ], fn ($v) => $v !== null))->all();
        $daten['dokumente'] = $item->documents->map(fn (ItemDocument $d) => [
            'dokument_id' => $d->id, 'typ' => ItemDocument::TYPES[$d->type] ?? $d->type, 'name' => $d->name,
            'groesse' => Darstellung::dateigroesse($d->file_size),
        ])->all();

        $zeilen = ["{$item->display_id} {$item->name}"];
        if ($item->is_in_inbox) {
            $zeilen[] = 'Liegt in der Inbox (noch nicht einsortiert).';
        }
        foreach (self::BESCHRIFTUNG as $feld => $titel) {
            $wert = $daten[$feld] ?? null;
            if ($wert !== null && $wert !== '') {
                $zeilen[] = "{$titel}: {$wert}";
            }
        }
        $zeilen[] = 'Rechnung vorhanden: '.($daten['rechnung_vorhanden'] ? 'ja' : 'nein');

        $zeilen[] = $zubehoer->isEmpty() ? 'Zubehör: keines' : "Zubehör ({$zubehoer->count()}):";
        foreach ($zubehoer as $z) {
            $zeilen[] = '- '.Darstellung::gegenstandZeile($z);
        }

        $produktbilder = $item->images->where('herkunft', ItemImage::HERKUNFT_PRODUKTBILD)->pluck('id');
        $zeilen[] = $item->images->isEmpty() ? 'Fotos: keine' : 'Fotos: '.$item->images->count().' (IDs '.$item->images->pluck('id')->implode(', ')
            .($produktbilder->isEmpty() ? '' : '; Produktbilder: '.$produktbilder->implode(', ')).')';
        $zeilen[] = $item->documents->isEmpty() ? 'Dokumente: keine' : 'Dokumente:';
        foreach ($daten['dokumente'] as $d) {
            $zeilen[] = "- {$d['typ']}: {$d['name']} ({$d['groesse']})";
        }

        return $this->antwort(implode("\n", $zeilen), $daten);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'gegenstand' => $schema->string()->required()->description('Kennung des Gegenstands: I42 oder 42'),
        ];
    }
}
