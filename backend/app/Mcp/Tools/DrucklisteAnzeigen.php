<?php

namespace App\Mcp\Tools;

use App\Actions\Druck\EtikettZiele;
use App\Mcp\Support\Darstellung;
use App\Models\PrintListItem;
use App\Models\User;
use App\Support\Etiketten\Etikettinhalt;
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

#[Name('druckliste-anzeigen')]
#[Title('Druckliste anzeigen')]
#[Description('Zeigt die persönliche Druckliste: Etiketten, die zum späteren Drucken gesammelt wurden (Kennung, Name, eigener Text, ob schon einmal ein Etikett gedruckt wurde). Drucken mit etiketten-drucken aus_druckliste=true, hinzufügen mit etiketten-drucken ziel=druckliste.')]
#[IsReadOnly]
#[IsIdempotent]
#[IsOpenWorld(false)]
class DrucklisteAnzeigen extends InventarTool
{
    public function __construct(private EtikettZiele $ziele) {}

    /** Wie in der Web-App: Druckliste ab Editor. */
    protected function erlaubt(?User $user): bool
    {
        return (bool) $user?->canEdit();
    }

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $user = $this->benutzer($request);
        $eintraege = [];

        foreach (PrintListItem::where('user_id', $user->id)->orderBy('id')->get() as $e) {
            $ziel = $this->ziele->laden($user, $e->art, $e->ziel_id);
            if (! $ziel) {
                continue; // gelöscht oder nicht sichtbar
            }
            $eintraege[] = [
                'kennung' => Etikettinhalt::aus($ziel)->kennung,
                'name' => $ziel->name,
                'text' => $e->override_text,
                'etikett_gedruckt_am' => Darstellung::zeit($ziel->etikett_gedruckt_am, 'Y-m-d'),
            ];
        }

        if ($eintraege === []) {
            return $this->antwort('Die Druckliste ist leer.', ['eintraege' => []]);
        }

        $zeilen = array_map(fn ($e) => "- {$e['kennung']} {$e['name']}"
            .($e['text'] ? " · Text «{$e['text']}»" : '')
            .($e['etikett_gedruckt_am'] ? " · Etikett schon gedruckt am {$e['etikett_gedruckt_am']}" : ''), $eintraege);

        return $this->antwort(count($eintraege)." Etiketten auf der Druckliste:\n".implode("\n", $zeilen), ['eintraege' => $eintraege]);
    }

    protected function protokollZusammenfassung(array $daten): ?string
    {
        return count($daten['eintraege'] ?? []).' auf der Druckliste';
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
