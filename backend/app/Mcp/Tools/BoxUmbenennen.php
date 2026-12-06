<?php

namespace App\Mcp\Tools;

use App\Actions\ActionException;
use App\Mcp\Support\Darstellung;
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

#[Name('box-umbenennen')]
#[Title('Box umbenennen oder beschreiben')]
#[Description('Ändert Name, Typ, Ort im Raum oder Beschreibung einer Box. Nur übergebene Felder werden geändert, ein leerer String löscht ein Feld (ausser name). In einen anderen Raum stellen: box-in-raum-stellen.')]
#[IsIdempotent]
#[IsOpenWorld(false)]
class BoxUmbenennen extends SchreibendesWerkzeug
{
    private const FELDER = ['name' => 'name', 'typ' => 'box_type', 'ort_im_raum' => 'location_detail', 'beschreibung' => 'description'];

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $request->validate([
            'box' => 'required',
            'name' => 'sometimes|required|string|max:255',
            'typ' => 'nullable|string|max:100',
            'ort_im_raum' => 'nullable|string|max:255',
            'beschreibung' => 'nullable|string',
        ]);
        $box = IdResolver::boxOrFail($request->get('box'));

        $daten = [];
        foreach (self::FELDER as $param => $spalte) {
            if (array_key_exists($param, $request->all())) {
                $wert = $request->get($param);
                $daten[$spalte] = $wert === '' ? null : $wert;
            }
        }
        if ($daten === []) {
            throw new ActionException('Keine Felder zum Ändern angegeben.', 422);
        }

        $box->update($daten);
        $box->load('room');

        return $this->antwort('Gespeichert: '.Darstellung::boxZeile($box), Darstellung::boxKurz($box));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'box' => $schema->string()->required()->description('Box: B10, 10 oder eindeutiger Name'),
            'name' => $schema->string()->description('Neuer Name'),
            'typ' => $schema->string()->description('Art der Box'),
            'ort_im_raum' => $schema->string()->description('Wo im Raum'),
            'beschreibung' => $schema->string(),
        ];
    }
}
