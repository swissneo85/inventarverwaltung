<?php

namespace App\Mcp\Tools;

use App\Actions\ActionException;
use App\Actions\Druck\AgentAuftraege;
use App\Mcp\Support\Darstellung;
use App\Models\PrintAgent;
use App\Models\PrintJob;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('druckstatus')]
#[Title('Druckstatus')]
#[Description('Zeigt, ob der Etikettendrucker (PC mit Druck-Agent) online ist, welches Band eingelegt ist, wie viele Aufträge warten und die letzten Druckaufträge. Mit «auftrag» (Nummer) den Stand eines einzelnen Auftrags inklusive Kennungen und Fehlermeldung.')]
#[IsReadOnly]
#[IsOpenWorld(false)]
class Druckstatus extends InventarTool
{
    private const STATUS = [
        PrintJob::PENDING => 'wartet',
        PrintJob::PRINTING => 'wird gedruckt',
        PrintJob::DONE => 'gedruckt',
        PrintJob::FAILED => 'fehlgeschlagen',
    ];

    public function __construct(private AgentAuftraege $auftraege) {}

    protected function ausfuehren(Request $request): Response|ResponseFactory
    {
        $p = $request->validate(['auftrag' => 'nullable|integer|min:1']);
        $this->auftraege->abgelaufeneZuruecksetzen();

        if (isset($p['auftrag'])) {
            return $this->einAuftrag((int) $p['auftrag']);
        }

        $agent = PrintAgent::statusDaten();
        $wartend = PrintJob::where('status', PrintJob::PENDING)
            ->selectRaw('bandbreite, count(*) as anzahl')->groupBy('bandbreite')->pluck('anzahl', 'bandbreite');
        $letzte = PrintJob::with('user:id,name')->withCount('items')->latest('id')->limit(10)->get();

        $zeilen = [$this->agentZeile($agent)];
        foreach ($wartend as $band => $anzahl) {
            $hinweis = $agent['online'] && $agent['bandbreite'] && (int) $band !== $agent['bandbreite'] ? ' (anderes Band eingelegt)' : '';
            $zeilen[] = "Wartend: {$anzahl} auf {$band}-mm-Band{$hinweis}";
        }
        $zeilen[] = $letzte->isEmpty() ? 'Noch keine Druckaufträge.' : 'Letzte Aufträge:';
        foreach ($letzte as $a) {
            $zeilen[] = $this->auftragZeile($a);
        }

        return $this->antwort(implode("\n", $zeilen), [
            'agent' => $agent,
            'wartend_nach_band' => $wartend->all(),
            'auftraege' => $letzte->map->kurz()->all(),
        ]);
    }

    private function einAuftrag(int $id): ResponseFactory
    {
        $auftrag = PrintJob::with(['user:id,name', 'items:id,print_job_id,position,kennung'])->find($id)
            ?? throw new ActionException("Druckauftrag #{$id} nicht gefunden (Aufträge werden nach 30 Tagen gelöscht).", 404);

        $zeilen = [$this->auftragZeile($auftrag), 'Etiketten: '.$auftrag->items->pluck('kennung')->implode(', ')];
        if ($auftrag->status === PrintJob::PENDING) {
            $zeilen[] = $this->agentZeile(PrintAgent::statusDaten());
        }

        return $this->antwort(implode("\n", $zeilen), ['auftrag' => $auftrag->kurz()]);
    }

    private function agentZeile(array $agent): string
    {
        if (! $agent['online']) {
            return 'Drucker offline'.($agent['zuletzt_gesehen'] ? ' (zuletzt gesehen '.Darstellung::zeit(\Illuminate\Support\Carbon::parse($agent['zuletzt_gesehen'])).')' : ' (Druck-Agent hat sich noch nie gemeldet)')
                .'. Aufträge warten, bis der PC läuft.';
        }

        return 'Drucker online'.($agent['bandbreite'] ? ", {$agent['bandbreite']}-mm-Band eingelegt" : '')
            .($agent['druckerstatus'] ? " ({$agent['druckerstatus']})" : '');
    }

    private function auftragZeile(PrintJob $a): string
    {
        $anzahl = $a->items_count ?? $a->items->count();

        return "- #{$a->id} ".(self::STATUS[$a->status] ?? $a->status)
            ." · {$anzahl} Etiketten · {$a->bandbreite} mm · {$a->vorlage} · ".($a->quelle === 'mcp' ? 'Claude' : 'Web')
            .($a->user ? " · {$a->user->name}" : '').' · '.Darstellung::zeit($a->created_at)
            .($a->fehler ? " · Fehler: {$a->fehler}" : '');
    }

    protected function protokollZusammenfassung(array $daten): ?string
    {
        return isset($daten['agent']) ? ($daten['agent']['online'] ? 'Drucker online' : 'Drucker offline') : null;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'auftrag' => $schema->integer()->min(1)->description('Nummer eines Druckauftrags, z. B. 12 (ohne: Übersicht)'),
        ];
    }
}
