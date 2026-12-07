<?php

namespace App\Mcp\Tools;

use App\Actions\Items\SearchItems;
use App\Models\Room;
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

#[Name('raeume-auflisten')]
#[Title('Räume auflisten')]
#[Description('Listet alle Räume mit Anzahl Boxen und Gegenständen. Die Zahl der Gegenstände schliesst Gegenstände in den Boxen des Raums und Zubehör ein (nur aktive). Details zu einem Raum: raum-anzeigen. ohne_etikett=true: nur Räume ohne gedrucktes Etikett.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class RaeumeAuflisten extends InventarTool
{
    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $user = $this->benutzer($request);
        $search = app(SearchItems::class);
        $ohneEtikett = (bool) ($request->validate(['ohne_etikett' => 'nullable|boolean'])['ohne_etikett'] ?? false);
        $rooms = Room::withCount('boxes')
            ->when($ohneEtikett, fn ($q) => $q->whereNull('etikett_gedruckt_am'))
            ->ordered()->get();

        if ($rooms->isEmpty()) {
            return Response::text($ohneEtikett ? 'Alle Räume haben schon ein Etikett.' : 'Es gibt noch keine Räume.');
        }

        $daten = $rooms->map(fn (Room $room) => [
            'id' => $room->display_id,
            'name' => $room->name,
            'beschreibung' => $room->description,
            'boxen' => $room->boxes_count,
            'gegenstaende' => $search->baseQuery($user, ['room_id' => $room->id], roomIncludesContents: true)->count(),
        ])->all();

        $zeilen = array_map(
            fn (array $r) => "{$r['id']} {$r['name']} · {$r['boxen']} Boxen · {$r['gegenstaende']} Gegenstände",
            $daten,
        );

        return $this->antwort(implode("\n", $zeilen), ['raeume' => $daten]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'ohne_etikett' => $schema->boolean()->description('nur Räume, für die noch nie ein Etikett gedruckt wurde'),
        ];
    }

    protected function protokollZusammenfassung(array $daten): ?string
    {
        return isset($daten['raeume']) ? count($daten['raeume']).' Räume' : null;
    }
}
