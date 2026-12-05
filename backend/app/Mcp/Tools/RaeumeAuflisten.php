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
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('raeume-auflisten')]
#[Title('Räume auflisten')]
#[Description('Listet alle Räume mit Anzahl Boxen und Gegenständen. Die Zahl der Gegenstände schliesst Gegenstände in den Boxen des Raums und Zubehör ein (nur aktive).')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class RaeumeAuflisten extends Tool
{
    public function handle(Request $request, SearchItems $search): Response|ResponseFactory
    {
        $user = $request->user();
        $rooms = Room::withCount('boxes')->ordered()->get();

        if ($rooms->isEmpty()) {
            return Response::text('Es gibt noch keine Räume.');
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

        return Response::make(Response::text(implode("\n", $zeilen)))
            ->withStructuredContent(['raeume' => $daten]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
