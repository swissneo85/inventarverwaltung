<?php

namespace App\Mcp\Tools;

use App\Actions\Items\SearchItems;
use App\Mcp\Support\Darstellung;
use App\Models\Item;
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

#[Name('gegenstaende-suchen')]
#[Title('Gegenstände suchen')]
#[Description(<<<'TXT'
    Sucht Gegenstände und liefert eine kompakte Trefferliste (Kennung, Name, Marke/Modell, Kategorie, Standort, Anzahl Fotos).
    Alle Filter sind freiwillig und werden kombiniert. «text» sucht einen Begriff in Name, Beschreibung, Marke, Modell,
    Seriennummer, Artikelnummer, EAN und Kaufort (ein Wort oder eine Wortfolge, kein UND über mehrere Wörter);
    eine Kennung wie I42, B10 oder R3 in «text» filtert genau danach.
    «raum» schliesst Gegenstände in den Boxen des Raums und Zubehör ein. «kategorie» schliesst Unterkategorien ein.
    Ohne «status» werden nur aktive Gegenstände gesucht. Für alle Details: gegenstand-anzeigen.
    TXT)]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class GegenstaendeSuchen extends InventarTool
{
    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $p = $request->validate([
            'text' => 'nullable|string|max:200',
            'raum' => 'nullable',
            'box' => 'nullable',
            'kategorie' => 'nullable',
            'status' => 'nullable|array',
            'status.*' => 'string|in:alle,'.implode(',', Item::STATUS_VALUES),
            'in_inbox' => 'nullable|boolean',
            'ohne_foto' => 'nullable|boolean',
            'garantie_laeuft_ab' => 'nullable|boolean',
            'mit_zubehoer' => 'nullable|boolean',
            'ohne_etikett' => 'nullable|boolean',
            'seite' => 'nullable|integer|min:1',
            'pro_seite' => 'nullable|integer|min:1|max:100',
        ], [
            'status.*.in' => 'Ungültiger Status. Erlaubt: alle, '.implode(', ', Item::STATUS_VALUES).'.',
        ]);

        $filter = [
            'per_page' => $p['pro_seite'] ?? 25,
            'page' => $p['seite'] ?? 1,
        ];

        if (filled($p['text'] ?? null)) {
            $filter['search'] = trim($p['text']);
        }
        if (filled($p['raum'] ?? null)) {
            $filter['room_id'] = IdResolver::roomOrFail($p['raum'])->id;
        }
        if (filled($p['box'] ?? null)) {
            $filter['box_id'] = IdResolver::boxOrFail($p['box'])->id;
        }
        if (filled($p['kategorie'] ?? null)) {
            $kategorie = IdResolver::categoryOrFail($p['kategorie']);
            $filter['category_ids'] = [$kategorie->id, ...$kategorie->getAllChildIds()];
        }
        if (! empty($p['status'])) {
            $filter['status'] = $p['status'];
        }
        if (isset($p['in_inbox'])) {
            $filter['in_inbox'] = $p['in_inbox'];
        }
        if ($p['ohne_foto'] ?? false) {
            $filter['no_photo'] = true;
        }
        if ($p['garantie_laeuft_ab'] ?? false) {
            $filter['warranty_expiring'] = true;
        }
        if ($p['ohne_etikett'] ?? false) {
            $filter['no_label'] = true;
        }
        if ($p['mit_zubehoer'] ?? false) {
            $filter['show_accessories'] = true;
        }

        $treffer = app(SearchItems::class)->paginate($this->benutzer($request), $filter, roomIncludesContents: true);
        $treffer->getCollection()->loadCount('images');

        $hinweis = $this->seitenhinweis($treffer->currentPage(), $treffer->lastPage(), $treffer->total());

        if ($treffer->total() === 0) {
            return $this->antwort('Keine Gegenstände gefunden.', ['treffer' => [], 'total' => 0]);
        }
        if ($treffer->isEmpty()) {
            return Response::error("Seite {$treffer->currentPage()} gibt es nicht. Es gibt {$treffer->lastPage()} Seiten.");
        }

        $zeilen = $treffer->getCollection()->map(fn (Item $i) => Darstellung::gegenstandZeile($i))->all();

        return $this->antwort(
            $hinweis."\n".implode("\n", $zeilen),
            [
                'treffer' => $treffer->getCollection()->map(fn (Item $i) => Darstellung::gegenstandKurz($i))->all(),
                'seite' => $treffer->currentPage(),
                'seiten' => $treffer->lastPage(),
                'total' => $treffer->total(),
            ],
        );
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'text' => $schema->string()->description('Suchbegriff oder Kennung (I42, B10, R3)'),
            'raum' => $schema->string()->description('Raum: R3, 3 oder eindeutiger Name. Schliesst Boxen und Zubehör im Raum ein.'),
            'box' => $schema->string()->description('Box: B10, 10 oder eindeutiger Name'),
            'kategorie' => $schema->string()->description('Kategorie: ID oder eindeutiger Name, inklusive Unterkategorien'),
            'status' => $schema->array()->items($schema->string()->enum(['alle', ...Item::STATUS_VALUES]))
                ->description('Lebenszyklus, Standard nur «aktiv». «alle» = ohne Filter.'),
            'in_inbox' => $schema->boolean()->description('true: nur Gegenstände in der Inbox, false: nur einsortierte'),
            'ohne_foto' => $schema->boolean()->description('nur Gegenstände ohne Foto'),
            'garantie_laeuft_ab' => $schema->boolean()->description('Garantie abgelaufen oder läuft in 30 Tagen ab'),
            'ohne_etikett' => $schema->boolean()->description('nur Gegenstände, für die noch nie ein Etikett gedruckt wurde (für Sammelaufträge mit etiketten-drucken)'),
            'mit_zubehoer' => $schema->boolean()->description('Zubehör als eigene Treffer zeigen (Standard: nein, ausser bei «raum»)'),
            'seite' => $schema->integer()->min(1)->description('Seite, Standard 1'),
            'pro_seite' => $schema->integer()->min(1)->max(100)->description('Treffer pro Seite, Standard 25, höchstens 100'),
        ];
    }
}
