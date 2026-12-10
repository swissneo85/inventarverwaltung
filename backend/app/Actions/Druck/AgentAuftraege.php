<?php

namespace App\Actions\Druck;

use App\Actions\ActionException;
use App\Models\Box;
use App\Models\Item;
use App\Models\PrintAgent;
use App\Models\PrintJob;
use App\Models\Room;
use Illuminate\Support\Facades\DB;

/**
 * Warteschlange aus Sicht des Druck-Agents: Auftrag abholen (atomar) und Ergebnis melden.
 */
class AgentAuftraege
{
    private const MODELLE = ['item' => Item::class, 'box' => Box::class, 'room' => Room::class];

    /**
     * Ältesten wartenden Auftrag holen und auf «printing» setzen. Atomar: Das UPDATE
     * greift nur, wenn der Auftrag noch «pending» ist; hat ihn jemand anders schon
     * geholt, wird der nächste versucht.
     *
     * @param  ?int  $bandbreite  nur Aufträge für dieses Band (eingelegtes Band); null = alle
     */
    public function abholen(PrintAgent $agent, ?int $bandbreite): ?PrintJob
    {
        $this->abgelaufeneZuruecksetzen();

        for ($versuch = 0; $versuch < 5; $versuch++) {
            $id = PrintJob::where('status', PrintJob::PENDING)
                ->when($bandbreite, fn ($q) => $q->where('bandbreite', $bandbreite))
                ->orderBy('id')
                ->value('id');

            if (! $id) {
                return null;
            }

            $geholt = PrintJob::where('id', $id)->where('status', PrintJob::PENDING)->update([
                'status' => PrintJob::PRINTING,
                'claimed_at' => now(),
                'print_agent_id' => $agent->id,
                'versuche' => DB::raw('versuche + 1'),
            ]);

            if ($geholt === 1) {
                return PrintJob::with('items')->find($id);
            }
        }

        return null;
    }

    /**
     * Aufträge, die zu lange auf «printing» hängen (Agent abgestürzt, PC aus), gehen
     * zurück auf «pending». Nach max_versuche Versuchen werden sie «failed», damit ein
     * kaputter Auftrag nicht endlos gedruckt wird.
     */
    public function abgelaufeneZuruecksetzen(): int
    {
        $grenze = now()->subSeconds(config('etiketten.claim_timeout_s'));
        $max = config('etiketten.max_versuche');

        // Teststreifen nie automatisch nochmals drucken: Einzeltest, Ergebnis unklar → fehlgeschlagen
        PrintJob::where('status', PrintJob::PRINTING)
            ->where('claimed_at', '<', $grenze)
            ->where('vorlage', 'test')
            ->update([
                'status' => PrintJob::FAILED,
                'fehler' => 'Teststreifen: Der Druck-Agent hat sich nicht zurückgemeldet. Teststreifen werden nicht wiederholt.',
                'finished_at' => now(),
            ]);

        PrintJob::where('status', PrintJob::PRINTING)
            ->where('claimed_at', '<', $grenze)
            ->where('versuche', '>=', $max)
            ->update([
                'status' => PrintJob::FAILED,
                'fehler' => "Nach {$max} Versuchen abgebrochen: Der Druck-Agent hat sich nicht zurückgemeldet.",
                'finished_at' => now(),
            ]);

        return PrintJob::where('status', PrintJob::PRINTING)
            ->where('claimed_at', '<', $grenze)
            ->update(['status' => PrintJob::PENDING, 'claimed_at' => null, 'print_agent_id' => null]);
    }

    /**
     * Ergebnis melden.
     *   done     gedruckt: etikett_gedruckt_am bei allen Zielen setzen
     *   failed   Fehler (Meldung wird gespeichert und in der Web-App angezeigt)
     *   zurueck  nicht gedruckt, wieder in die Warteschlange (z. B. Drucker plötzlich offline)
     *
     * @throws ActionException 409, wenn der Auftrag nicht in Arbeit ist
     */
    public function melden(PrintJob $auftrag, string $status, ?string $meldung): PrintJob
    {
        // Doppelte Meldung (Agent wiederholt nach Netzwerkfehler): nichts tun
        if (($status === 'done' && $auftrag->status === PrintJob::DONE)
            || ($status === 'failed' && $auftrag->status === PrintJob::FAILED)) {
            return $auftrag;
        }

        // Späte Meldung: Der Auftrag war abgeholt, ist aber nach der Zeitüberschreitung schon
        // zurückgestellt oder als fehlgeschlagen markiert. Der Agent weiss es besser:
        // «done» oder «failed» übernehmen, damit er nicht nochmals gedruckt wird.
        $verspaetet = $auftrag->versuche > 0
            && in_array($auftrag->status, [PrintJob::PENDING, PrintJob::FAILED], true)
            && in_array($status, ['done', 'failed'], true);

        if (! $verspaetet && $auftrag->status !== PrintJob::PRINTING) {
            throw new ActionException("Auftrag #{$auftrag->id} ist nicht in Arbeit (Status: {$auftrag->status}).", 409);
        }

        return DB::transaction(function () use ($auftrag, $status, $meldung) {
            match ($status) {
                'done' => $this->erledigt($auftrag),
                'failed' => $auftrag->update([
                    'status' => PrintJob::FAILED,
                    'fehler' => $meldung ?: 'Unbekannter Fehler beim Drucken.',
                    'finished_at' => now(),
                ]),
                'zurueck' => $auftrag->update([
                    'status' => PrintJob::PENDING,
                    'claimed_at' => null,
                    'print_agent_id' => null,
                    'fehler' => $meldung,
                    // Kein echter Fehlversuch
                    'versuche' => max(0, $auftrag->versuche - 1),
                ]),
            };

            return $auftrag->refresh();
        });
    }

    private function erledigt(PrintJob $auftrag): void
    {
        $jetzt = now();
        $auftrag->update(['status' => PrintJob::DONE, 'fehler' => null, 'finished_at' => $jetzt]);

        $auftrag->items()->whereNotNull('art')->get()->groupBy('art')
            ->each(function ($items, $art) use ($jetzt) {
                $modell = self::MODELLE[$art] ?? null;
                $modell && $modell::whereIn('id', $items->pluck('ziel_id'))->update(['etikett_gedruckt_am' => $jetzt]);
            });
    }
}
