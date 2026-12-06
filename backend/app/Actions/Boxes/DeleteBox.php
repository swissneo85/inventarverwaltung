<?php

namespace App\Actions\Boxes;

use App\Actions\ActionException;
use App\Actions\Items\MoveItem;
use App\Actions\Ziel;
use App\Models\Box;
use Illuminate\Support\Facades\DB;

class DeleteBox
{
    public function __construct(private MoveItem $move) {}

    /**
     * Löscht eine Box. Gezählt werden alle Gegenstände, auch archivierte, damit nichts
     * ohne Ort zurückbleibt.
     *
     * Ohne $inhaltNach muss die Box leer sein (Verhalten der API). Mit $inhaltNach wird
     * der Inhalt erst dorthin verschoben, alles in einer Transaktion.
     *
     * @return int Anzahl verschobener Gegenstände
     *
     * @throws ActionException 400, wenn die Box nicht leer ist und kein Ziel angegeben ist;
     *                         422, wenn das Ziel die Box selbst ist
     */
    public function handle(Box $box, ?Ziel $inhaltNach = null): int
    {
        $count = $box->items()->count();
        if ($count > 0 && ! $inhaltNach) {
            throw new ActionException("Box ist nicht leer – bitte zuerst Inhalt verschieben oder entfernen. ({$count} Items vorhanden)", 400);
        }
        if ($inhaltNach?->box?->id === $box->id) {
            throw new ActionException('Der Inhalt kann nicht in die Box verschoben werden, die gelöscht wird.', 422);
        }

        DB::transaction(function () use ($box, $inhaltNach) {
            foreach ($box->items()->get() as $item) {
                $this->move->toZiel($item, $inhaltNach);
            }
            $box->delete();
        });

        return $count;
    }
}
