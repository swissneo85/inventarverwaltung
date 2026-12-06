<?php

namespace App\Mcp\Tools;

use App\Actions\Boxes\CreateBox;
use App\Mcp\Support\Darstellung;
use App\Support\IdResolver;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('box-anlegen')]
#[Title('Box anlegen')]
#[Description('Legt eine neue Box an. Ohne raum landet sie in der Inbox.')]
#[IsOpenWorld(false)]
class BoxAnlegen extends SchreibendesWerkzeug
{
    public function __construct(private CreateBox $create) {}

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $p = $request->validate([
            'name' => 'required|string|max:255',
            'raum' => 'nullable',
            'typ' => 'nullable|string|max:100',
            'ort_im_raum' => 'nullable|string|max:255',
            'beschreibung' => 'nullable|string',
        ]);

        $box = $this->create->handle([
            'name' => $p['name'],
            'room_id' => filled($p['raum'] ?? null) ? IdResolver::roomOrFail($p['raum'])->id : null,
            'box_type' => $p['typ'] ?? null,
            'location_detail' => $p['ort_im_raum'] ?? null,
            'description' => $p['beschreibung'] ?? null,
        ]);
        $box->load('room');

        return $this->antwort('Angelegt: '.Darstellung::boxZeile($box), Darstellung::boxKurz($box));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->required()->description('Name der Box, z. B. Werkzeugkiste'),
            'raum' => $schema->string()->description('Raum: R3, 3 oder eindeutiger Name. Ohne: Inbox'),
            'typ' => $schema->string()->description('Art der Box, z. B. Kiste, Schublade, Regal'),
            'ort_im_raum' => $schema->string()->description('Wo im Raum, z. B. «Regal links, oben»'),
            'beschreibung' => $schema->string(),
        ];
    }
}
